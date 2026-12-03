<?php

namespace App\Support;

use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Once;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Crawls the app as one signed-in user through the HTTP kernel (no network,
 * no browser) and checks every clickable on every page it reaches.
 *
 * Used by `php artisan bro360:check-links` and tests/Feature/NavigationLinksTest.
 * The caller owns the database: wrap a crawl in a transaction that is rolled
 * back, because some GET pages write rows (access logs, notification read).
 *
 * Download, preview, QR and export links are resolved, not requested
 * (see resolve()), so the crawl never streams files or calls Google Drive.
 *
 * Checks per HTML page (failure categories):
 *  - link-dead          a[href] is empty, "#" or javascript:
 *  - link-broken        an internal a[href] / [data-href] / GET form answers >= 400
 *                       (one redirect hop is followed)
 *  - anchor-missing     #fragment has no element with that id on the target page
 *  - form-route-missing form[action] matches no route
 *  - form-method        the route exists but not for the form's method (_method spoofing honoured)
 *  - form-forbidden     the route's can: middleware denies this user (policies are not checked)
 *  - onclick-not-focusable  onclick on a div/span/tr/td/li/... without tabindex
 *  - no-accessible-name a / button with no accessible name
 *  - icon-unlabeled     icon-only a / button with no aria-label / title / hidden text
 *  - dead-clickable     role=button, cursor:pointer, a.btn without href, or a
 *                       type=button button with no handler, href or JS hook
 *  - page-error         a crawled page itself answered >= 500
 */
class LinkCrawler
{
    /** Paths that are fetched for their status only (never parsed). */
    public const STATUS_ONLY = '#(/download|/preview|/qr-code|[?&]export=|/storage/)#';

    /** Paths that are never requested. */
    public const SKIP = '#(^/logout$|^/auth/google|^/google/drive/(connect|callback)|\.(css|js|map|png|jpe?g|gif|svg|ico|webp|woff2?|ttf|pdf)$)#i';

    /** Start pages, crawled first. Sidebar links come next (depth 1 from /dashboard). */
    public const START = ['/dashboard', '/my-work', '/notifications', '/profile', '/search?q=a'];

    private const NATIVE_FOCUSABLE = ['a', 'button', 'input', 'select', 'textarea', 'summary', 'label', 'option', 'details', 'iframe', 'area', 'form', 'body', 'html', 'dialog'];

    private const GENERIC_CLASSES = ['btn', 'button', 'active', 'open', 'show', 'hidden', 'is-active', 'link', 'icon', 'small', 'primary', 'secondary', 'ghost', 'danger'];

    private HttpKernel $kernel;

    /** @var array<string, true> */
    private array $hosts;

    private string $sharedScripts;

    private ?User $user = null;

    /** Per-crawl state. */
    private array $status = [];      // url => [code, error]

    private array $ids = [];         // url => [id => true]

    private array $fragments = [];   // [page, targetUrl, fragment]

    private array $failures = [];    // key => failure

    private array $scripts = [];     // md5 => [page, body, type]

    private int $links = 0;

    private int $forms = 0;

    private int $fetches = 0;

    private int $pages = 0;

    private int $unvisited = 0;

    private array $timings = [];     // url => seconds

    /**
     * $maxPages limits fetches per crawl. It is checked before each queued
     * URL, so following a redirect hop can go one fetch over. Hosts treated as internal
     * are localhost, 127.0.0.1 and the APP_URL host. public/js/*.js is read
     * once so handlers bound from shared scripts count for every page.
     */
    public function __construct(?HttpKernel $kernel = null, private int $maxPages = 400)
    {
        $this->kernel = $kernel ?? app(HttpKernel::class);

        $this->hosts = array_fill_keys(array_filter([
            'localhost', '127.0.0.1',
            parse_url((string) config('app.url'), PHP_URL_HOST),
        ]), true);

        $this->sharedScripts = '';
        foreach (glob(public_path('js/*.js')) ?: [] as $file) {
            $this->sharedScripts .= "\n".file_get_contents($file);
        }
    }

    /**
     * Crawl as $user, breadth-first from $start (default START; paths with no
     * GET route are dropped), until the queue is empty or maxPages fetches
     * are used. Resets all per-crawl state first, so one instance can crawl
     * several users in turn. Returns:
     *  [user, pages, fetches, links, forms, unvisited, failures => list of
     *   [category, page, detail, count], scripts => md5 => [page, body, type],
     *   slowest => the five slowest URLs => seconds]
     *
     * @param  list<string>|null  $start
     */
    public function crawl(User $user, ?array $start = null): array
    {
        $this->user = $user;
        $this->status = $this->ids = $this->fragments = $this->failures = $this->scripts = [];
        $this->links = $this->forms = $this->fetches = $this->pages = $this->unvisited = 0;
        $this->timings = [];

        $queue = [];
        $queued = [];
        foreach ($start ?? self::START as $path) {
            if ($this->routeExists($path, 'GET')) {
                $queue[] = [$path, null];
                $queued[$path] = true;
            }
        }

        while ($queue) {
            [$url, $from] = array_shift($queue);

            if ($this->fetches >= $this->maxPages) {
                $this->unvisited = count($queue) + 1;
                break;
            }

            [$code, $error, $html] = preg_match(self::STATUS_ONLY, $url)
                ? [...$this->resolve($url), null]
                : $this->visit($url, true);
            if ($code >= 400) {
                $from === null
                    ? $this->fail('page-error', $url, "$url answered $code $error")
                    : $this->fail('link-broken', $from, "$url answered $code $error");
            }
            if ($html === null) {
                continue;
            }

            $this->pages++;
            foreach ($this->inspect($url, $html) as $next) {
                if (! isset($queued[$next])) {
                    $queued[$next] = true;
                    $queue[] = [$next, $url];
                }
            }
        }

        // #fragment targets: only pages that were actually parsed are known.
        foreach ($this->fragments as [$page, $target, $fragment]) {
            if (isset($this->ids[$target]) && ! isset($this->ids[$target][$fragment])) {
                $this->fail('anchor-missing', $page, "#$fragment not found on $target");
            }
        }

        return [
            'user' => $user->email,
            'pages' => $this->pages,
            'fetches' => $this->fetches,
            'links' => $this->links,
            'forms' => $this->forms,
            'unvisited' => $this->unvisited,
            'failures' => array_values($this->failures),
            'scripts' => $this->scripts,
            'slowest' => array_slice((function (array $t) { arsort($t); return array_map(fn ($s) => round($s, 2), $t); })($this->timings), 0, 5, true),
        ];
    }

    /**
     * Run the in-page checks on one HTML document without crawling
     * (link targets are not requested). Returns the failure list.
     */
    public function checkHtml(User $user, string $page, string $html): array
    {
        $this->user = $user;
        $this->failures = $this->fragments = $this->ids = [];
        $this->inspect($page, $html);
        foreach ($this->fragments as [$from, $target, $fragment]) {
            if ($target === $page && ! isset($this->ids[$page][$fragment])) {
                $this->fail('anchor-missing', $from, "#$fragment not found on $target");
            }
        }

        return array_values($this->failures);
    }

    /**
     * GET $url as the current user, following one internal redirect hop.
     * Returns [status, error, html|null]; html only for parseable 200 pages.
     */
    private function visit(string $url, bool $parse): array
    {
        [$code, $error, $html, $location] = $this->request($url, $parse);

        if ($code >= 300 && $code < 400 && $location !== null) {
            $next = $this->internal($location, $url);
            if ($next === null || preg_match(self::SKIP, parse_url($next, PHP_URL_PATH) ?? '')) {
                return [$code, '', null];
            }
            if (isset($this->status[$next])) {
                return [$this->status[$next][0], $this->status[$next][1], null];
            }
            [$code, $error, $html] = $this->request($next, $parse);
            $this->status[$next] = [$code, $error];
            if ($html !== null) {
                $url = $next;
            }
        }

        $this->status[$url] = [$code, $error];

        return [$code, $error, $html];
    }

    /**
     * Status of a download / preview / export link without running its
     * controller (those stream files or call Google Drive): the route must
     * exist for GET, its can: middleware must pass and its route models must
     * resolve. Returns [status, error].
     */
    private function resolve(string $url): array
    {
        $this->fetches++;
        $request = Request::create($url, 'GET');
        try {
            $route = Route::getRoutes()->match($request);
        } catch (Throwable $e) {
            return [$e instanceof MethodNotAllowedHttpException ? 405 : 404, '(no GET route)'];
        }
        if ($ability = $this->deniedAbility($route)) {
            return [403, "(needs $ability)"];
        }
        try {
            $route->bind($request);
            app('router')->substituteBindings($route);
            app('router')->substituteImplicitBindings($route);
        } catch (Throwable $e) {
            return [404, '('.class_basename($e).')'];
        }
        $this->status[$url] = [200, ''];

        return [200, ''];
    }

    /** The first can: ability of $route this user is denied, or null. */
    private function deniedAbility(RoutingRoute $route): ?string
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_starts_with($middleware, 'can:')) {
                continue;
            }
            $args = explode(',', substr($middleware, 4));
            if (count($args) === 1 && Gate::forUser($this->user)->denies($args[0])) {
                return $args[0]; // policies with route models are not checked here
            }
        }

        return null;
    }

    /**
     * One GET through the HTTP kernel as the crawl user. Returns
     * [status, error, html|null, Location|null]; html is only set when
     * $parse is true and the response is a 200 HTML page (not a stream or
     * file). A thrown exception is reported as status 599. Records timing.
     */
    private function request(string $url, bool $parse): array
    {
        $this->fetches++;
        // Each request must look like a fresh one: re-apply the user and
        // drop once() memos and scoped singletons left by the previous page.
        Auth::guard('web')->setUser($this->user);
        if (class_exists(Once::class)) {
            Once::flush();
        }
        app()->forgetScopedInstances();

        $started = microtime(true);
        try {
            $request = Request::create($url, 'GET');
            $response = $this->kernel->handle($request);
        } catch (Throwable $e) {
            return [599, class_basename($e).': '.$e->getMessage(), null, null];
        } finally {
            $this->timings[$url] = microtime(true) - $started;
        }

        $code = $response->getStatusCode();
        $error = '';
        if ($code >= 500 && property_exists($response, 'exception') && $response->exception) {
            $e = $response->exception;
            $error = '('.class_basename($e).': '.mb_strimwidth($e->getMessage(), 0, 200).' @ '.basename($e->getFile()).':'.$e->getLine().')';
        }

        $location = $response->headers->get('Location');
        $html = null;
        if ($parse && $code === 200
            && ! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse
            && str_contains((string) $response->headers->get('Content-Type'), 'html')) {
            $html = (string) $response->getContent();
        }

        return [$code, $error, $html, $location];
    }

    /**
     * Parse one page, record failures, return the internal URLs to crawl next.
     *
     * @return list<string>
     */
    private function inspect(string $page, string $html): array
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($doc);

        $ids = [];
        foreach ($xpath->query('//*[@id]') as $el) {
            $ids[$el->getAttribute('id')] = true;
        }
        $this->ids[$page] = $ids;

        // Inline scripts: for --js, and as the "handler" corpus for this page.
        $pageScripts = $this->sharedScripts;
        foreach ($xpath->query('//script[not(@src)]') as $script) {
            $type = strtolower(trim($script->getAttribute('type')));
            if (! in_array($type, ['', 'text/javascript', 'application/javascript', 'module'], true)) {
                continue;
            }
            $body = $script->textContent;
            if (trim($body) === '') {
                continue;
            }
            $pageScripts .= "\n".$body;
            $this->scripts[md5($body)] ??= ['page' => $page, 'body' => $body, 'type' => $type === 'module' ? 'module' : 'script'];
        }

        $next = [];

        // a[href]
        foreach ($xpath->query('//a[@href][not(ancestor::template)]') as $a) {
            $this->links++;
            $href = trim($a->getAttribute('href'));
            if ($href === '' || $href === '#' || str_starts_with(strtolower($href), 'javascript:')) {
                $this->fail('link-dead', $page, 'a[href="'.$href.'"] '.$this->describe($a));

                continue;
            }
            if ($url = $this->target($href, $page)) {
                $next[] = $url;
            }
        }

        // [data-href]
        foreach ($xpath->query('//*[@data-href][not(ancestor::template)]') as $el) {
            $this->links++;
            $href = trim($el->getAttribute('data-href'));
            if ($href === '' || $href === '#' || str_starts_with(strtolower($href), 'javascript:')) {
                $this->fail('link-dead', $page, 'data-href="'.$href.'" '.$this->describe($el));
            } elseif ($url = $this->target($href, $page)) {
                $next[] = $url;
            }
        }

        // form[action] and button[formaction]
        foreach ($xpath->query('//form[not(ancestor::template)]') as $form) {
            $this->forms++;
            $method = strtoupper($form->getAttribute('method') ?: 'GET');
            $spoof = $xpath->query('.//input[@name="_method"]', $form)->item(0);
            if ($method === 'POST' && $spoof instanceof DOMElement && $spoof->getAttribute('value') !== '') {
                $method = strtoupper($spoof->getAttribute('value'));
            }
            $actions = [$form->hasAttribute('action') ? $form->getAttribute('action') : ''];
            foreach ($xpath->query('.//*[@formaction]', $form) as $button) {
                $actions[] = $button->getAttribute('formaction');
            }
            foreach ($actions as $action) {
                if ($url = $this->checkForm(trim($action), $method, $page, $form)) {
                    $next[] = $url;
                }
            }
        }

        // Clickables: names, focusability, handlers.
        foreach ($xpath->query('//*') as $el) {
            $this->inspectElement($el, $page, $pageScripts, $xpath);
        }

        return $next;
    }

    /**
     * Resolve a link: records fragment checks, returns the internal URL to
     * fetch (without fragment) or null when it is external / skipped.
     */
    private function target(string $href, string $page): ?string
    {
        if (preg_match('#^(mailto|tel|data|blob):#i', $href)) {
            return null;
        }

        [$withoutFragment, $fragment] = array_pad(explode('#', $href, 2), 2, null);
        $url = $withoutFragment === '' ? $page : $this->internal($withoutFragment, $page);
        if ($url === null) {
            return null;
        }
        if ($fragment !== null && $fragment !== '') {
            $this->fragments[] = [$page, $url, rawurldecode($fragment)];
        }
        if ($url === $page || preg_match(self::SKIP, parse_url($url, PHP_URL_PATH) ?? '')) {
            return null;
        }

        return $url;
    }

    /** Same-origin URL as path?query, or null for external. */
    private function internal(string $href, string $base): ?string
    {
        $parts = parse_url($href);
        if ($parts === false) {
            return null;
        }
        if (isset($parts['scheme']) && ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['host']) && ! isset($this->hosts[strtolower($parts['host'])])) {
            return null;
        }

        $path = $parts['path'] ?? '';
        if ($path === '') {
            $path = parse_url($base, PHP_URL_PATH) ?: '/';
        } elseif ($path[0] !== '/') {
            $dir = rtrim(dirname(parse_url($base, PHP_URL_PATH) ?: '/'), '/\\');
            $path = $dir.'/'.$path;
        }
        $path = '/'.ltrim($path, '/');

        return $path.(isset($parts['query']) && $parts['query'] !== '' ? '?'.$parts['query'] : '');
    }

    /**
     * Check one form action (or button formaction) against the route table
     * for its effective method: dead action, missing route, wrong method or a
     * can: middleware this user fails. Returns the URL to crawl for internal
     * GET forms that point to another page, otherwise null.
     */
    private function checkForm(string $action, string $method, string $page, DOMElement $form): ?string
    {
        if ($action === '#' || str_starts_with(strtolower($action), 'javascript:')) {
            $this->fail('link-dead', $page, 'form[action="'.$action.'"] '.$this->describe($form));

            return null;
        }

        $url = $action === '' ? $page : $this->internal(explode('#', $action, 2)[0], $page);
        if ($url === null) {
            return null; // external form (none expected)
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $where = "$method $path ".$this->describe($form);

        try {
            $route = Route::getRoutes()->match(Request::create($path, $method));
        } catch (MethodNotAllowedHttpException) {
            $this->fail('form-method', $page, $where);

            return null;
        } catch (NotFoundHttpException) {
            $this->fail('form-route-missing', $page, $where);

            return null;
        }

        if ($ability = $this->deniedAbility($route)) {
            $this->fail('form-forbidden', $page, "$where needs $ability");
        }

        // GET forms (filters, search) must also open.
        return $method === 'GET' && $url !== $page && ! preg_match(self::SKIP, $path) ? $url : null;
    }

    /**
     * Per-element accessibility and clickability checks (onclick-not-focusable,
     * no-accessible-name, icon-unlabeled, dead-clickable). Hidden elements and
     * disabled ones (for the dead-clickable check) are skipped. $scripts is the
     * page's inline JS plus public/js, used to detect handlers bound by id/class.
     */
    private function inspectElement(DOMElement $el, string $page, string $scripts, DOMXPath $xpath): void
    {
        $tag = strtolower($el->tagName);
        if ($this->isHidden($el)) {
            return;
        }

        $role = strtolower(trim($el->getAttribute('role')));
        $hasTabindex = $el->hasAttribute('tabindex');
        $isNative = in_array($tag, self::NATIVE_FOCUSABLE, true);

        // onclick on something the keyboard cannot reach.
        if ($el->hasAttribute('onclick') && ! $isNative && ! $hasTabindex) {
            $this->fail('onclick-not-focusable', $page, $this->describe($el));
        }

        // Accessible names for links and buttons.
        $isLink = $tag === 'a' && $el->hasAttribute('href');
        $isButton = $tag === 'button' || in_array($role, ['button', 'link', 'tab', 'menuitem'], true)
            || ($tag === 'input' && in_array(strtolower($el->getAttribute('type')), ['button', 'submit', 'reset'], true));
        if ($isLink || $isButton) {
            if ($this->accessibleName($el, $xpath) === '') {
                $this->fail($this->hasIcon($el) ? 'icon-unlabeled' : 'no-accessible-name', $page, $this->describe($el));
            }
        }

        // Things that look clickable but have nothing behind them.
        if ($el->hasAttribute('disabled') || $el->getAttribute('aria-disabled') === 'true') {
            return;
        }
        $style = strtolower(str_replace(' ', '', $el->getAttribute('style')));
        $classes = preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [];
        $looksClickable =
            (in_array($role, ['button', 'link'], true) && ! $isLink && $tag !== 'button')
            || (str_contains($style, 'cursor:pointer') && ! $isNative)
            || ($tag === 'a' && ! $el->hasAttribute('href') && ! $el->hasAttribute('name') && ($classes !== [''] || $el->hasAttribute('role')))
            || ($tag === 'button' && strtolower($el->getAttribute('type')) === 'button');

        if ($looksClickable && ! $this->hasHandler($el, $classes, $scripts)) {
            $this->fail('dead-clickable', $page, $this->describe($el));
        }
    }

    /**
     * Heuristic: does something make this element do anything? True for an
     * on* / data-* / popover / command / aria-controls / form / href / Alpine
     * click attribute, an id or a non-generic class (4+ chars) mentioned in the
     * page's scripts, or a data-* hook on an ancestor up to the form or body.
     * It errs toward passing (a name mentioned in a script is not proof of a
     * handler), so only clickables with no plausible hook at all are flagged.
     *
     * @param  list<string>  $classes
     */
    private function hasHandler(DOMElement $el, array $classes, string $scripts): bool
    {
        foreach ($el->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if (str_starts_with($name, 'on') || str_starts_with($name, 'data-')
                || in_array($name, ['popovertarget', 'commandfor', 'command', 'aria-controls', 'form', 'href', 'x-on:click', '@click'], true)) {
                return true;
            }
        }

        $id = $el->getAttribute('id');
        if ($id !== '' && str_contains($scripts, $id)) {
            return true;
        }
        foreach ($classes as $class) {
            if (strlen($class) >= 4 && ! in_array($class, self::GENERIC_CLASSES, true) && str_contains($scripts, $class)) {
                return true;
            }
        }

        // A handler bound on an ancestor (event delegation via a data-* attribute named in the scripts).
        for ($parent = $el->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            foreach ($parent->attributes as $attribute) {
                if (str_starts_with(strtolower($attribute->name), 'data-') && str_contains($scripts, substr($attribute->name, 5))) {
                    return true;
                }
            }
            if ($parent->tagName === 'form' || $parent->tagName === 'body') {
                break;
            }
        }

        return false;
    }

    /**
     * Simplified accessible-name computation: aria-label, then title, then
     * the text of aria-labelledby targets, then value/alt for inputs, then
     * visible text content. '' when the element has no name.
     */
    private function accessibleName(DOMElement $el, DOMXPath $xpath): string
    {
        foreach (['aria-label', 'title'] as $attribute) {
            if (trim($el->getAttribute($attribute)) !== '') {
                return trim($el->getAttribute($attribute));
            }
        }
        if ($labelledBy = trim($el->getAttribute('aria-labelledby'))) {
            $text = '';
            foreach (preg_split('/\s+/', $labelledBy) as $id) {
                $node = $xpath->query('//*[@id="'.str_replace('"', '', $id).'"]')->item(0);
                $text .= $node ? $node->textContent : '';
            }
            if (trim($text) !== '') {
                return trim($text);
            }
        }
        if (strtolower($el->tagName) === 'input') {
            return trim($el->getAttribute('value') ?: $el->getAttribute('alt'));
        }

        return trim($this->visibleText($el));
    }

    /**
     * Text a screen reader would read inside $el: text nodes, img alt, svg
     * title / aria-label and child aria-labels, skipping aria-hidden and
     * hidden children. Whitespace is collapsed.
     */
    private function visibleText(DOMElement $el): string
    {
        $text = '';
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($child->getAttribute('aria-hidden') === 'true' || $child->hasAttribute('hidden')) {
                    continue;
                }
                $tag = strtolower($child->tagName);
                if ($tag === 'img') {
                    $text .= ' '.$child->getAttribute('alt');
                } elseif ($tag === 'svg') {
                    $title = $child->getElementsByTagName('title')->item(0);
                    $text .= ' '.($title?->textContent ?? $child->getAttribute('aria-label'));
                } else {
                    $text .= ' '.($child->getAttribute('aria-label') ?: $this->visibleText($child));
                }
            } elseif ($child->nodeType === XML_TEXT_NODE) {
                $text .= $child->textContent;
            }
        }

        return preg_replace('/\s+/u', ' ', $text) ?? '';
    }

    /**
     * Whether the element contains an icon: an i / svg / img descendant, or
     * 'fa-' / 'icon' anywhere in its outer HTML (usually a class). Decides
     * icon-unlabeled vs no-accessible-name.
     */
    private function hasIcon(DOMElement $el): bool
    {
        foreach (['i', 'svg', 'img'] as $tag) {
            if ($el->getElementsByTagName($tag)->length > 0) {
                return true;
            }
        }

        return (bool) preg_match('/\b(fa-|icon)/', $el->ownerDocument->saveHTML($el));
    }

    /**
     * Whether the element is never rendered or is removed from the
     * accessibility tree: inside template / noscript / script, or under an
     * aria-hidden="true" ancestor. aria-hidden on the element itself does not
     * count, so a hidden-but-clickable element is still checked.
     */
    private function isHidden(DOMElement $el): bool
    {
        for ($node = $el; $node instanceof DOMElement; $node = $node->parentNode) {
            $tag = strtolower($node->tagName);
            if ($tag === 'template' || $tag === 'noscript' || $tag === 'script') {
                return true;
            }
            if ($node->hasAttribute('aria-hidden') && $node->getAttribute('aria-hidden') === 'true' && $node !== $el) {
                return true;
            }
        }

        return false;
    }

    /** Short, stable identification of an element: its opening tag plus text. */
    private function describe(DOMElement $el): string
    {
        $attributes = [];
        foreach ($el->attributes as $attribute) {
            if (in_array($attribute->name, ['id', 'class', 'href', 'action', 'role', 'onclick', 'type', 'data-href', 'name', 'style'], true)) {
                $attributes[] = $attribute->name.'="'.mb_strimwidth($attribute->value, 0, 70, '…').'"';
            }
        }
        $text = trim(mb_strimwidth(trim($this->visibleText($el)), 0, 40, '…'));

        return '<'.strtolower($el->tagName).($attributes ? ' '.implode(' ', $attributes) : '').'>'.($text !== '' ? " \"$text\"" : '');
    }

    /** Whether any registered route matches $url for $method. */
    private function routeExists(string $url, string $method): bool
    {
        try {
            Route::getRoutes()->match(Request::create($url, $method));

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Record a failure. Identical category + detail (e.g. the same sidebar
     * link on every page) is kept once with a count and the first page seen.
     */
    private function fail(string $category, string $page, string $detail): void
    {
        $key = $category.'|'.$detail;
        if (isset($this->failures[$key])) {
            $this->failures[$key]['count']++;

            return;
        }
        $this->failures[$key] = ['category' => $category, 'page' => $page, 'detail' => $detail, 'count' => 1];
    }
}

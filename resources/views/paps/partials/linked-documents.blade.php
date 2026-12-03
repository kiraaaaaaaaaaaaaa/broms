{{--
    "Linked documents" panel for the PAP and activity pages: the reverse of
    DocumentLink. Expects:
      $documents    Collection<Document> from ReportService::linkedDocuments
                    (already limited to documents the viewer may open), each
                    with ->via (the tasks it is linked through)
      $description  one line under the title
      $openableTaskIds  int[]|null  task ids the viewer may open (links "via")
      $emptyBody    string|null  what fills the panel, for the empty state
      $from         string|null  origin carried on task links ("pap:{id}" or
                    "activity:{id}") so the task page's Back returns here
      $linkPap      Pap|null  on the PAP page: show "Link a document" (live
                    search, lookup.documents) and Unlink buttons
      $unlinkableIds int[]  documents linked to $linkPap directly that the
                    viewer may unlink (DocumentPolicy::link)
      $level        int  heading level of the panel (default 2)
    Renders nothing when the viewer cannot open documents at all. Long
    lists show 10 rows at a time (client paging, public/js/table-tools.js).
--}}
@php
    $openableTaskIds = $openableTaskIds ?? [];
    $from = $from ?? null;
    $linkPap = $linkPap ?? null;
    $unlinkableIds = $unlinkableIds ?? [];
    $canSeeDocuments = \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Document::class);
@endphp

@if($canSeeDocuments)
<x-panel id="linked-documents" title="Linked documents" :description="$description" :level="$level ?? 2">
    @if($linkPap)
        <form method="POST" action="{{ route('paps.documents.link', $linkPap) }}" class="x-tab-filter" data-print-hide>
            @csrf
            <div class="field">
                <label for="link_document_id">Link a document</label>
                {{-- Not "required": an empty required picker is drawn as an
                     error before anyone types. The server asks for a choice. --}}
                <select name="document_id" id="link_document_id"
                        data-remote="{{ route('lookup.documents') }}" placeholder="Type a control number or subject"
                        aria-describedby="link_document_help @error('document_id') link_document_error @enderror"
                        @error('document_id') aria-invalid="true" @enderror>
                    <option value="">Type a control number or subject</option>
                </select>
                <p class="field-help" id="link_document_help">Only documents you can open are listed. Linking needs the office holding the document.</p>
                @error('document_id')
                    <p class="field-error" id="link_document_error"><x-icon concept="error" /> {{ $message }}</p>
                @enderror
            </div>
            <button type="submit" class="btn btn--secondary"><x-icon concept="link" /> Link document</button>
        </form>
    @endif

    @if($documents->isEmpty())
        <x-empty compact icon="documents"
                 title="No linked documents"
                 :body="$emptyBody ?? ($linkPap ? 'Link a document above, or open a document in the logbook and link it to this PAP or to one of its tasks.' : 'Documents appear here when someone links them to this PAP or to one of its tasks from the document page.')" />
    @else
        <div class="table-wrap">
            <table class="table table--compact" data-client-page="10" data-client-page-label="documents">
                <caption class="visually-hidden">Documents linked to this record or its tasks</caption>
                <thead>
                    <tr>
                        <th scope="col">Control no.</th>
                        <th scope="col">Subject</th>
                        <th scope="col">Logbook</th>
                        <th scope="col">Status</th>
                        <th scope="col">Linked to</th>
                        <th scope="col">Date</th>
                        @if($unlinkableIds)<th scope="col"><span class="visually-hidden">Actions</span></th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($documents as $document)
                        @php $date = $document->date_received ?? $document->document_date ?? $document->created_at; @endphp
                        <tr>
                            <td class="nowrap"><x-control-no :value="$document->controlNumber()" :href="route('documents.show', $document)" label="control number" /></td>
                            <td><a href="{{ route('documents.show', $document) }}">{{ $document->displaySubject() ?: 'Untitled document' }}</a></td>
                            <td>
                                @if($document->classification)
                                    <span class="tag">{{ $document->classification }}</span>
                                @else
                                    <span class="nil">—</span>
                                @endif
                            </td>
                            <td><x-status :status="$document->status()" /></td>
                            <td>
                                @forelse($document->via as $task)
                                    <x-control-no :value="$task->controlNumber()"
                                                  :href="in_array((int) $task->id, $openableTaskIds, true) ? route('tasks.show', array_filter(['task' => $task->id, 'from' => $from])) : null"
                                                  :copy="false" />
                                    @unless($loop->last)<span aria-hidden="true">, </span>@endunless
                                @empty
                                    This PAP
                                @endforelse
                            </td>
                            <td class="nowrap tnum">{{ $date?->display() ?? '—' }}</td>
                            @if($unlinkableIds)
                                <td class="table__actions">
                                    @if($linkPap && in_array((int) $document->id, $unlinkableIds, true))
                                        <form method="POST" action="{{ route('paps.documents.unlink', [$linkPap, $document]) }}"
                                              data-confirm
                                              data-confirm-tone="warning"
                                              data-confirm-title="Unlink {{ $document->controlNumber() }}?"
                                              data-confirm-text="The document stays in the logbook; it is only no longer listed under {{ $linkPap->pap_code }}. Links through its tasks are kept."
                                              data-confirm-button="Unlink document">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn--secondary btn--sm">
                                                <x-icon name="link-slash" /> Unlink<span class="visually-hidden"> {{ $document->controlNumber() }}</span>
                                            </button>
                                        </form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-panel>
@endif

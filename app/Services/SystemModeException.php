<?php

namespace App\Services;

use RuntimeException;

/**
 * A System mode change that was refused or failed. The message is written
 * for the person on the System mode screen (plain language, no SQL).
 *
 * Thrown by SystemModeService; SystemSettingsController flashes the message
 * as an error and SystemModeCommand (bro360:mode) prints it.
 */
class SystemModeException extends RuntimeException {}

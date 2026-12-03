<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A user assigned to a PAP (table pap_assignments, unique per PAP and user).
 * Reached through Pap::assignments(), but the model is an empty stub and no
 * screen writes these rows; PAP visibility comes from focal person, creator
 * and task assignments instead (App\Services\PapScope).
 */
class PapAssignment extends Model
{
    //
}

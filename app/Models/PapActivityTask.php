<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A planned task line / template under a PAP activity (table
 * pap_activity_tasks). Referenced by Pap::activityTasks() and
 * Task::activityTask() (tasks.pap_activity_task_id), but the model is an
 * empty stub: no screen creates or lists these rows yet.
 */
class PapActivityTask extends Model
{
    //
}

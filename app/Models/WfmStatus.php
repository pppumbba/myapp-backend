<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status of a workflow, or a global one (workflow_meta_id null): a ready-made status the
 * project manager offers to drop into any workflow, which then gets its own copy of it.
 * meta_id is the form opened for a record moving into it.
 */
class WfmStatus extends Model
{
    protected $table = 'wfm_status';

    public $timestamps = false;

    protected $fillable = ['code', 'name', 'workflow_meta_id', 'color', 'meta_id', 'label_name'];

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Meta::class, 'workflow_meta_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(Meta::class, 'meta_id');
    }
}

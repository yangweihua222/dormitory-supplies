<?php

namespace App\Models;

use App\Enums\EnvCleaningStatus;
use App\Enums\RepairFollowType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RepairFollow extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'type', 'check_at',
        'maintain_content', 'maintain_unit', 'maintain_cost',
        'location', 'problem_desc', 'submitted', 'approved',
        'status', 'reporter_id', 'remark',
    ];

    protected function casts(): array
    {
        return [
            'check_at' => 'datetime:Y-m-d H:i:s',
            'type' => RepairFollowType::class,
            'status' => EnvCleaningStatus::class,
            'maintain_cost' => 'decimal:2',
        ];
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}

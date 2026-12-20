<?php

namespace App\Models;

use App\Enums\LostFoundCategory;
use App\Enums\LostFoundStatus;
use App\Enums\LostFoundType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class LostFound extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'item_date', 'type', 'item_name', 'category', 'location', 'description',
        'reporter_id', 'contact', 'status', 'claimant', 'claimed_at', 'remark',
    ];

    protected function casts(): array
    {
        return [
            'item_date' => 'date:Y-m-d',
            'claimed_at' => 'date:Y-m-d',
            'type' => LostFoundType::class,
            'category' => LostFoundCategory::class,
            'status' => LostFoundStatus::class,
        ];
    }

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function attachments()
    {
        return $this->hasMany(Attachment::class, 'related_id')->where('related_type', 'lost_found');
    }
}

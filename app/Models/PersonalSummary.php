<?php

namespace App\Models;

use App\Enums\SummaryPeriod;
use App\Enums\SummaryPhotoType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PersonalSummary extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'title',
        'period_type',
        'period_start',
        'period_end',
        'description',
        'attachment_id',
        'photo_type',
    ];

    protected $casts = [
        'period_type' => SummaryPeriod::class,
        'period_start' => 'date',
        'period_end' => 'date',
        'photo_type' => SummaryPhotoType::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** 当前挂接的附件（attachment_id） */
    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'attachment_id');
    }

    /** 该总结名下的全部附件（related_type='personal_summary'） */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'related_id')->where('related_type', 'personal_summary');
    }
}

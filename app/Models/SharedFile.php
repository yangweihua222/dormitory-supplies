<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 共享空间文件：全员可见，编辑/删除限本人或管理员 */
class SharedFile extends Model
{
    use HasFactory;

    protected $fillable = [
        'uploader_id',
        'title',
        'original_name',
        'file_type',
        'mime_type',
        'size',
        'path',
        'description',
    ];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }
}

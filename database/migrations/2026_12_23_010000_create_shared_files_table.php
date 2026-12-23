<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('uploader_id')->nullable()->constrained('users')->nullOnDelete()->comment('上传人');
            $table->string('title', 150)->comment('展示标题');
            $table->string('original_name', 255)->comment('原始文件名');
            $table->string('file_type', 20)->comment('image/video/document/archive');
            $table->string('mime_type', 120)->nullable()->comment('MIME 类型');
            $table->unsignedBigInteger('size')->default(0)->comment('字节大小');
            $table->string('path', 255)->comment('相对存储路径');
            $table->string('description', 500)->nullable()->comment('备注说明');
            $table->timestamps();
            $table->index('created_at');
            $table->index('uploader_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_files');
    }
};

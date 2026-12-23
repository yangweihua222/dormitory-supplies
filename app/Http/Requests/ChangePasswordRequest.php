<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password'],
            'new_password' => ['required', 'string', 'min:6', 'max:64', 'confirmed', 'different:current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => '请输入原密码',
            'current_password.current_password' => '原密码不正确',
            'new_password.required' => '请输入新密码',
            'new_password.min' => '新密码至少 6 位',
            'new_password.max' => '新密码最多 64 位',
            'new_password.confirmed' => '两次输入的新密码不一致',
            'new_password.different' => '新密码不能与原密码相同',
        ];
    }
}

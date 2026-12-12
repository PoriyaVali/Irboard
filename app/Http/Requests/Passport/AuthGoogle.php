<?php

namespace App\Http\Requests\Passport;

use Illuminate\Foundation\Http\FormRequest;

class AuthGoogle extends FormRequest
{
    /**
     * قوانین اعتبارسنجی
     * فقط code از گوگل نیاز است (می‌تونه در GET یا POST باشه)
     */
    public function rules()
    {
        return [
            'invite_code' => 'nullable|string',
            'code' => 'required_without:error|string',
            'error' => 'sometimes|string',
            'redirect_uri' => 'sometimes|url',
        ];
    }

    /**
     * پیام‌های خطا
     */
    public function messages()
    {
        return [
            'code.required_without' => 'Google authorization code is required',
        ];
    }
}

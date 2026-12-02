<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AdminPageSize
{
    public const OPTIONS = [25, 50, 100, 500];

    public static function from(Request $request): int
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', Rule::in(self::OPTIONS)]]);
        return (int) ($data['per_page'] ?? 25);
    }
}

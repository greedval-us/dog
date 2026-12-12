<?php

namespace App\Http;

use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Validator;

final class PageCursor
{
    public static function chronological(?string $encoded, string $timestamp): ?Cursor
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }

        $cursor = Cursor::fromEncoded($encoded);
        abort_if($cursor === null, 422);
        $parameters = $cursor->toArray();
        abort_unless(is_bool($parameters['_pointsToNextItems'] ?? null), 422);
        Validator::make($parameters, [
            'id' => ['required', 'regex:/^[1-9][0-9]{0,17}$/'],
            $timestamp => ['required', 'string', 'date_format:Y-m-d H:i:s'],
        ])->validate();

        return $cursor;
    }
}

<?php

namespace App\Modules\Inventory;

final class ItemArtwork
{
    public static function url(string $itemCode): ?string
    {
        if (! preg_match('/\A[a-z0-9_-]+\z/', $itemCode)) {
            return null;
        }

        $path = 'images/items/'.$itemCode.'.webp';

        return is_file(public_path($path)) ? asset($path) : null;
    }
}

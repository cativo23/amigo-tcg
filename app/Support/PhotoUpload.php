<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The one validation rule for a member's card photo, shared by the add
 * screen and the card editor: JPEG, PNG or WebP, up to 5 MB, and at most
 * `amigotcg.photos.max_side_px` on either side. Laravel reads the size from
 * the image header, so an oversized image is refused without decoding it.
 */
final class PhotoUpload
{
    public static function rule(): string
    {
        $max = self::maxSide();

        return "nullable|image|mimes:jpeg,png,webp|max:5120|dimensions:max_width={$max},max_height={$max}";
    }

    public static function tooLargeMessage(): string
    {
        return 'Photos can be at most '.number_format(self::maxSide()).' pixels on each side.';
    }

    private static function maxSide(): int
    {
        return config()->integer('amigotcg.photos.max_side_px');
    }
}

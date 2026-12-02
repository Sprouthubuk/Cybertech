<?php

namespace App\Support;

/** Launch drop content shared by the seeder and the data update for existing sites. */
class LaunchContent
{
    public static function safeDropOne(): array
    {
        $img = fn (string $f) => '/images/'.$f;
        return [
            'slug' => 'the-safe-nintendo-switch-2',
            'title' => 'The Safe: Nintendo Switch 2 Setup + instant wins',
            'prize_name' => 'Nintendo Switch 2 Setup',
            'description' => 'Every entry is issued as an encrypted CyberTech Security Keycard. Scratch it to decrypt the code: instant prizes and credit unlock on the spot. Every ticket is also in the weekly draw for the full Nintendo Switch 2 setup: the console with Mario Kart World, a Pro Controller, an extra pair of Joy-Con, the official carrying case, a 256GB microSD Express card and The Legend of Zelda: Ocarina of Time.',
            'image_url' => $img('prize-switch2-mario-kart-world.webp'),
            'gallery' => json_encode([
                $img('prize-switch2-mario-kart-world.webp'),
                $img('prize-switch2-pro-controller.webp'),
                $img('prize-switch2-joy-con.webp'),
                $img('prize-switch2-carry-case.webp'),
                $img('prize-sandisk-microsd-express-256.webp'),
                $img('prize-zelda-ocarina-of-time.webp'),
            ]),
            'specs' => json_encode([
                ['k' => 'CONSOLE', 'v' => 'Nintendo Switch 2 + Mario Kart World'],
                ['k' => 'CONTROLLER', 'v' => 'Nintendo Switch 2 Pro Controller'],
                ['k' => 'EXTRA CONTROLLERS', 'v' => 'Nintendo Switch 2 Joy-Con pair'],
                ['k' => 'CASE', 'v' => 'Official Nintendo Switch 2 Black All-in-One Carrying Case'],
                ['k' => 'STORAGE', 'v' => 'SanDisk microSD Express 256GB (Mario edition)'],
                ['k' => 'GAME', 'v' => 'The Legend of Zelda: Ocarina of Time'],
            ]),
        ];
    }
}

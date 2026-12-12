<?php

namespace App\Support;

class SantunanExportName
{
    public static function chairman(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        return preg_replace_callback('/\A(\s*)(Bu|bu|Pak|pak)(?=\s|$)/u',
            fn ($match) => $match[1].['Bu' => 'Ibu', 'bu' => 'ibu', 'Pak' => 'Bapak', 'pak' => 'bapak'][$match[2]],
            $name);
    }
}

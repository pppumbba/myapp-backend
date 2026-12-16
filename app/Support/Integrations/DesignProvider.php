<?php

namespace App\Support\Integrations;

use App\Models\Integration;

/**
 * A design tool pictures come from (Figma, Canva): renders one frame, image fill or page of a
 * file as bytes, so DesignImports keeps our own copy (the tools' own links expire).
 */
interface DesignProvider
{
    /** The formats it can hand back, first the default. @return list<string> */
    public function formats(): array;

    /**
     * The picture's bytes: $key is the file or design, $node the frame, image fill or page.
     *
     * @return array{bytes: string, mime: string}
     */
    public function render(Integration $integration, string $key, ?string $node, string $format, ?float $scale): array;
}

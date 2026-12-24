<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace SeatMap;

/** A booth, a seat or a table on the plan: whatever is sold as one. Its price is the product's, never a copy of it. */
final readonly class Place
{
    /**
     * @param string $id never changes, because sales point at it
     * @param string $name what customers read, such as B12
     * @param int $x its middle on the plan, like `$y`; both, `$width` and `$height` are in the units of the plan
     * @param int $turned in degrees, clockwise
     * @param int $product the product or variation that is sold; 0 when it isn't for sale
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $x,
        public int $y,
        public int $width,
        public int $height,
        public bool $round = false,
        public int $turned = 0,
        public int $product = 0,
        public string $section = '',
    ) {}

    /** Null for one that couldn't be told apart from others or seen. */
    public static function read(mixed $stored): ?self
    {
        $stored = Stored::list($stored);
        $id = Stored::text($stored['id'] ?? '');
        [$width, $height] = [Stored::number($stored['width'] ?? 0), Stored::number($stored['height'] ?? 0)];

        return preg_match('/^[a-z0-9-]{1,40}$/D', $id) !== 1 || $width === 0 || $height === 0 ? null : new self(
            $id,
            Stored::text($stored['name'] ?? ''),
            Stored::number($stored['x'] ?? 0),
            Stored::number($stored['y'] ?? 0),
            $width,
            $height,
            ($stored['round'] ?? false) === true,
            Stored::number($stored['turned'] ?? 0) % 360,
            Stored::number($stored['product'] ?? 0),
            Stored::text($stored['section'] ?? ''),
        );
    }

    /** @return array<string, bool|int|string> what `read()` reads */
    public function stored(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'x' => $this->x,
            'y' => $this->y,
            'width' => $this->width,
            'height' => $this->height,
            'round' => $this->round,
            'turned' => $this->turned,
            'product' => $this->product,
            'section' => $this->section,
        ];
    }
}

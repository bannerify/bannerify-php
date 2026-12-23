<?php

declare(strict_types=1);

namespace Bannerify\Types;

/**
 * Template modification
 * 
 * Generated from OpenAPI spec: Modification schema
 */
class Modification implements \JsonSerializable
{
    /**
     * @param string $name The layer name of the modification
     * @param string|null $text You can modify the text layer with this field
     * @param string|null $src The source image for the modification
     * @param string|null $color The color for the modification
     * @param bool|null $visible Set the visibility of the field
     * @param string|null $qrcode Modify the qrcode layer content with this field
     * @param string|null $barcode Modify the barcode layer content with this field
     * @param float|null $star Star value
     * @param array|null $rows The rows of a table, chart or key value layer
     * @param array|null $columns The columns of a table layer
     * @param string|null $background The fill color of a frame, rectangle or oval, or of the box behind a text
     * @param float|null $size The font size of a text or link layer, in pixels
     * @param string|null $icon The icon of an icon layer
     * @param string|null $href The URL of a link layer
     * @param string|null $title The heading of an alert, or the job title of a signature
     * @param string|null $date The date of a signature layer
     * @param array|null $values The fields of a component layer, by field key
     */
    public function __construct(
        public string $name,
        public ?string $text = null,
        public ?string $src = null,
        public ?string $color = null,
        public ?bool $visible = null,
        public ?string $qrcode = null,
        public ?string $barcode = null,
        public ?float $star = null,
        public ?array $rows = null,
        public ?array $columns = null,
        public ?string $background = null,
        public ?float $size = null,
        public ?string $icon = null,
        public ?string $href = null,
        public ?string $title = null,
        public ?string $date = null,
        public ?array $values = null,
    ) {
    }

    /**
     * Create from array
     * 
     * @param array $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: $data['name'],
            text: $data['text'] ?? null,
            src: $data['src'] ?? null,
            color: $data['color'] ?? null,
            visible: $data['visible'] ?? null,
            qrcode: $data['qrcode'] ?? null,
            barcode: $data['barcode'] ?? null,
            star: $data['star'] ?? null,
            rows: $data['rows'] ?? null,
            columns: $data['columns'] ?? null,
            background: $data['background'] ?? null,
            size: $data['size'] ?? null,
            icon: $data['icon'] ?? null,
            href: $data['href'] ?? null,
            title: $data['title'] ?? null,
            date: $data['date'] ?? null,
            values: $data['values'] ?? null,
        );
    }

    /**
     * Convert to array
     * 
     * @return array
     */
    public function toArray(): array
    {
        $data = ['name' => $this->name];

        if ($this->text !== null) {
            $data['text'] = $this->text;
        }
        if ($this->src !== null) {
            $data['src'] = $this->src;
        }
        if ($this->color !== null) {
            $data['color'] = $this->color;
        }
        if ($this->visible !== null) {
            $data['visible'] = $this->visible;
        }
        if ($this->qrcode !== null) {
            $data['qrcode'] = $this->qrcode;
        }
        if ($this->barcode !== null) {
            $data['barcode'] = $this->barcode;
        }
        if ($this->star !== null) {
            $data['star'] = $this->star;
        }
        if ($this->rows !== null) {
            $data['rows'] = $this->rows;
        }
        if ($this->columns !== null) {
            $data['columns'] = $this->columns;
        }
        if ($this->background !== null) {
            $data['background'] = $this->background;
        }
        if ($this->size !== null) {
            $data['size'] = $this->size;
        }
        if ($this->icon !== null) {
            $data['icon'] = $this->icon;
        }
        if ($this->href !== null) {
            $data['href'] = $this->href;
        }
        if ($this->title !== null) {
            $data['title'] = $this->title;
        }
        if ($this->date !== null) {
            $data['date'] = $this->date;
        }
        if ($this->values !== null) {
            $data['values'] = $this->values;
        }

        return $data;
    }

    /**
     * The request body leaves out every field that is null, because the API
     * rejects a null value.
     *
     * @return array
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}


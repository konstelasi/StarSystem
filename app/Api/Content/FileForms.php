<?php

namespace App\Api\Content;

use App\Files\File;

/**
 * Files as the content API gives them out.
 */
final class FileForms
{
    /**
     * A file as an entry shows it.
     *
     * @return array{id: string, name: string, url: string, mime: string, size: int, width: int|null, height: int|null, alt: string|null}
     */
    public function inEntry(File $file): array
    {
        return [
            'id' => $file->uuid,
            'name' => $file->original_name,
            'url' => $file->url(),
            'mime' => $file->mime,
            'size' => $file->size,
            'width' => $file->width,
            'height' => $file->height,
            'alt' => $file->alt,
        ];
    }

    /**
     * A file as the addresses for files show it.
     *
     * @return array<string, mixed>
     */
    public function whole(File $file): array
    {
        return [
            ...$this->inEntry($file),
            'kind' => $file->kind(),
            'folder' => $file->folder,
            'created_at' => Moment::write($file->created_at),
        ];
    }
}

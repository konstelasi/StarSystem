<?php

namespace App\Import\WordPress;

use DOMDocument;
use DOMElement;
use Generator;
use XMLReader;

/**
 * Walks a WordPress export one element of its channel at a time, so memory
 * stays flat however large the file is.
 *
 * WordPress never writes a document type, so a file with one is refused
 * before any entity in it could be expanded or fetched.
 */
final class WxrReader
{
    private const UNREADABLE = 'This file is damaged or cut off. Download the export from WordPress again.';

    private const NOT_AN_EXPORT = 'This is not a WordPress export file. In WordPress, open Tools, then Export.';

    /**
     * The channel's child elements after the first $skip, keyed by their
     * position counted from 1. Skipped ones are passed over without being
     * built.
     *
     * @return Generator<int, DOMElement>
     *
     * @throws WxrException
     */
    public function elements(string $path, int $skip = 0): Generator
    {
        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader;

        try {
            if (! is_file($path) || ! $reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new WxrException('The export file is no longer there.');
            }

            $this->enterChannel($reader);

            $position = 0;
            $open = $reader->read();

            while ($open && $reader->depth >= 2) {
                if ($reader->depth === 2 && $reader->nodeType === XMLReader::ELEMENT) {
                    if (++$position > $skip) {
                        $element = @$reader->expand(new DOMDocument);

                        if (! $element instanceof DOMElement) {
                            throw new WxrException(self::UNREADABLE);
                        }

                        yield $position => $element;
                    }

                    $open = $reader->next();

                    continue;
                }

                $open = $reader->read();
            }

            // The channel must end where it should, or the file was cut off.
            if (! $open || $reader->nodeType !== XMLReader::END_ELEMENT) {
                throw new WxrException(self::UNREADABLE);
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function enterChannel(XMLReader $reader): void
    {
        $root = false;

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw new WxrException('This file declares a document type, which a WordPress export never does. It was not read.');
            }

            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if (! $root) {
                if ($reader->name !== 'rss') {
                    break;
                }

                $root = true;

                continue;
            }

            if ($reader->depth === 1 && $reader->name === 'channel' && ! $reader->isEmptyElement) {
                return;
            }
        }

        throw new WxrException(self::NOT_AN_EXPORT);
    }
}

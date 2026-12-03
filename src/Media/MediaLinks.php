<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Media;

/**
 * The address a link to a medium leads to (decision 0383): the file of a
 * document or an SVG, as the field file gives it, the largest size of
 * another image. It follows a new version of the medium, so a replaced
 * price list keeps its links.
 */
final readonly class MediaLinks
{
    /** The width of an image a link opens, the largest of the ladder. */
    private const int IMAGE_WIDTH = 2560;

    public function __construct(
        private Media $media,
        private MediaDrafts $drafts,
        private MediaUrls $urls,
    ) {}

    /**
     * Null for a medium that is gone or cannot be linked, e.g. a video.
     */
    public function href(string $id): ?string
    {
        $medium = $this->media->fetchById($id);

        if (null === $medium) {
            return null;
        }

        $medium = $this->drafts->seen($medium);

        if (null !== MediaUrls::fileExtension($medium->type)) {
            return $this->urls->file($medium);
        }

        if (!$medium->isImage()) {
            return null;
        }

        $widths = MediaUrls::widths($medium, self::IMAGE_WIDTH);

        return $this->urls->url($medium, [] === $widths ? $medium->width : max($widths), 0, MediaUrls::fallback($medium));
    }
}

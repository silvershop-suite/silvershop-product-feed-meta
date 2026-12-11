<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Meta;

use SilverShop\ProductFeed\Format\ChannelFeed;
use SilverShop\ProductFeed\Format\FeedFormat;
use SilverStripe\Control\Director;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The RSS 2.0 + {@code g:} namespace serializer — the syntax half of the Meta channel. Meta's RSS-XML catalog feed
 * is RSS 2.0 declaring the Google namespace ({@code xmlns:g="http://base.google.com/ns/1.0"}) with {@code g:}-prefixed
 * field names, so this serializer is the same generic renderer as the Google connector's: it has zero channel- or
 * platform-specific logic and simply walks the attribute map {@link MetaChannelFeed::mapItem()} produces.
 *
 * This is a deliberate Meta-local copy so the connector is self-contained and carries no dependency on the Google
 * connector; promoting it into the product-feed core is the de-dup move once a third RSS+{@code g:} connector lands.
 *
 * It streams a well-formed, XML-escaped feed: the {@code <rss><channel>} header with the shop's title/link/
 * description, one {@code <item>} per mapped product, then the closing tags. It handles three value shapes
 * generically: a scalar (one tag), a list of scalars (a repeated tag, e.g. {@code g:additional_image_link}), and a
 * list of assoc arrays or a single assoc array (a nested group, e.g. {@code g:shipping}).
 */
class RssGFormat implements FeedFormat
{
    use Injectable;

    private const INDENT = '    ';

    public function getContentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    public function getFileExtension(): string
    {
        return 'xml';
    }

    public function renderHeader(SiteConfig $siteConfig, ChannelFeed $channel): string
    {
        $title = trim((string) $siteConfig->getField('Title'));
        if ($title === '') {
            $title = 'Product feed';
        }
        $link = (string) Director::absoluteBaseURL();
        $description = trim((string) $siteConfig->getField('Tagline'));
        if ($description === '') {
            $description = $title;
        }

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss xmlns:g="http://base.google.com/ns/1.0" version="2.0">' . "\n"
            . '  <channel>' . "\n"
            . '    <title>' . $this->escape($title) . '</title>' . "\n"
            . '    <link>' . $this->escape($link) . '</link>' . "\n"
            . '    <description>' . $this->escape($description) . '</description>' . "\n";
    }

    public function renderItem(array $mapped): string
    {
        return '    <item>' . "\n"
            . $this->renderTags($mapped, 3)
            . '    </item>' . "\n";
    }

    public function renderFooter(): string
    {
        return '  </channel>' . "\n" . '</rss>' . "\n";
    }

    /**
     * Render an attribute map into XML tags. Scalars become one tag; a list of scalars becomes repeated tags; a
     * nested array (assoc, or a list of assoc) becomes nested group(s). Empty values are skipped.
     *
     * @param array<string, mixed> $tags
     */
    private function renderTags(array $tags, int $depth): string
    {
        $out = '';
        foreach ($tags as $name => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (is_array($value)) {
                if (array_is_list($value)) {
                    foreach ($value as $element) {
                        $out .= is_array($element)
                            ? $this->group((string) $name, $element, $depth)
                            : $this->tag((string) $name, (string) $element, $depth);
                    }
                } else {
                    $out .= $this->group((string) $name, $value, $depth);
                }
                continue;
            }

            $out .= $this->tag((string) $name, (string) $value, $depth);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $children
     */
    private function group(string $name, array $children, int $depth): string
    {
        $pad = str_repeat(self::INDENT, $depth);

        return $pad . '<' . $name . '>' . "\n"
            . $this->renderTags($children, $depth + 1)
            . $pad . '</' . $name . '>' . "\n";
    }

    private function tag(string $name, string $value, int $depth): string
    {
        return str_repeat(self::INDENT, $depth) . '<' . $name . '>' . $this->escape($value) . '</' . $name . '>' . "\n";
    }

    /**
     * XML-escaped text. XML can't hold every character a product text can have: a control character (a vertical tab
     * or form feed pasted from a word processor) makes the whole file unreadable for the channel, so it is left out,
     * and a broken (non UTF-8) character becomes a question mark instead of emptying the whole value.
     */
    private function escape(string $value): string
    {
        $value = (string) preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            mb_scrub($value, 'UTF-8')
        );

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

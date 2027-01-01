<?php

declare(strict_types=1);

namespace Capell\StatamicImporter\Support;

use Closure;
use Illuminate\Support\Str;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Turns Statamic Markdown or Bard (ProseMirror) content into sanitised HTML.
 *
 * Raw HTML inside Markdown is escaped, links are limited to safe schemes and the
 * result always passes through an allow-list sanitiser. Antlers tags are left as
 * inert text and never evaluated.
 */
final class StatamicContentRenderer
{
    private const int MAX_INPUT_LENGTH = 1_000_000;

    private const int MAX_BARD_DEPTH = 40;

    /** Stands in for a link to another entry until the address of that entry is known. */
    private const string ENTRY_LINK = '/capell-statamic-entry/';

    private ?HtmlSanitizer $sanitizer = null;

    /** @var list<string> Bard node or set types with no HTML equivalent, collected while rendering. */
    private array $unmappedBard = [];

    public static function containsAntlers(string $text): bool
    {
        return preg_match('/\{\{.*?\}\}/s', $text) === 1;
    }

    /**
     * Puts the address of an entry where the text links to the entry. A link whose entry has none becomes plain words.
     *
     * @param  Closure(string): ?string  $address  entry id => address
     */
    public static function resolveEntryLinks(string $html, Closure $address): string
    {
        return preg_replace_callback('/ href="' . preg_quote(self::ENTRY_LINK, '/') . '([A-Za-z0-9_-]+)([^"]*)"/', static function (array $matches) use ($address): string {
            $url = $address($matches[1]);

            return $url === null ? '' : ' href="' . e($url) . $matches[2] . '"';
        }, $html) ?? $html;
    }

    public function markdown(string $markdown): string
    {
        // Tables and struck-out words belong to Statamic's Markdown as well.
        $converter = new GithubFlavoredMarkdownConverter([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 50,
        ]);

        return $this->sanitize((string) $converter->convert($this->markEntryLinks($markdown)));
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @return array{html: string, unmapped: list<string>}
     */
    public function bard(array $nodes): array
    {
        $this->unmappedBard = [];
        $html = $this->sanitize($this->bardNodes($nodes, 0));

        return ['html' => $html, 'unmapped' => array_values(array_unique($this->unmappedBard))];
    }

    public function sanitize(string $html): string
    {
        if (mb_strlen($html) > self::MAX_INPUT_LENGTH) {
            $html = mb_substr($html, 0, self::MAX_INPUT_LENGTH);
        }

        return $this->sanitizer()->sanitize($html);
    }

    /** @param array<array-key, mixed> $nodes */
    private function bardNodes(array $nodes, int $depth): string
    {
        if ($depth > self::MAX_BARD_DEPTH) {
            $this->unmappedBard[] = 'nesting deeper than ' . self::MAX_BARD_DEPTH;

            return '';
        }

        $html = '';

        foreach ($nodes as $node) {
            if (is_array($node)) {
                $html .= $this->bardNode($node, $depth);
            }
        }

        return $html;
    }

    /** @param array<array-key, mixed> $node */
    private function bardNode(array $node, int $depth): string
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $content = is_array($node['content'] ?? null) ? $node['content'] : [];
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $children = fn (): string => $this->bardNodes($content, $depth + 1);

        // Statamic before 3.4 stored bullet_list where later versions store bulletList.
        return match (Str::camel($type)) {
            'text' => $this->bardText($node),
            'paragraph' => '<p>' . $children() . '</p>',
            'heading' => $this->bardHeading($attrs, $children()),
            'bulletList' => '<ul>' . $children() . '</ul>',
            'orderedList' => '<ol>' . $children() . '</ol>',
            'listItem' => '<li>' . $children() . '</li>',
            'blockquote' => '<blockquote>' . $children() . '</blockquote>',
            'codeBlock' => '<pre><code>' . $children() . '</code></pre>',
            'table' => '<table><tbody>' . $children() . '</tbody></table>',
            'tableRow' => '<tr>' . $children() . '</tr>',
            'tableHeader' => '<th>' . $children() . '</th>',
            'tableCell' => '<td>' . $children() . '</td>',
            'horizontalRule' => '<hr>',
            'hardBreak' => '<br>',
            // What stands around the words is unknown here, but the words are the owner's.
            default => $this->unmappedBardNode($type, $attrs) . $children(),
        };
    }

    /** @param array<array-key, mixed> $attrs */
    private function unmappedBardNode(string $type, array $attrs): string
    {
        if ($type === 'set') {
            $values = is_array($attrs['values'] ?? null) ? $attrs['values'] : [];
            $setType = is_string($values['type'] ?? null) ? $values['type'] : 'unknown';
            $this->unmappedBard[] = 'set:' . $setType;

            return '';
        }

        $this->unmappedBard[] = 'node:' . ($type === '' ? 'unknown' : $type);

        return '';
    }

    /** @param array<array-key, mixed> $attrs */
    private function bardHeading(array $attrs, string $inner): string
    {
        $level = is_numeric($attrs['level'] ?? null) ? max(1, min(6, (int) $attrs['level'])) : 2;

        return sprintf('<h%1$d>%2$s</h%1$d>', $level, $inner);
    }

    /** @param array<array-key, mixed> $node */
    private function bardText(array $node): string
    {
        $text = is_string($node['text'] ?? null) ? e($node['text']) : '';
        $marks = is_array($node['marks'] ?? null) ? $node['marks'] : [];

        foreach ($marks as $mark) {
            if (! is_array($mark)) {
                continue;
            }

            $markType = is_string($mark['type'] ?? null) ? $mark['type'] : '';
            $markAttrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];

            $text = match ($markType) {
                'bold' => '<strong>' . $text . '</strong>',
                'italic' => '<em>' . $text . '</em>',
                'underline' => '<u>' . $text . '</u>',
                'strike' => '<s>' . $text . '</s>',
                'code' => '<code>' . $text . '</code>',
                'link' => is_string($markAttrs['href'] ?? null)
                    ? '<a href="' . e($this->markEntryLinks($markAttrs['href'])) . '">' . $text . '</a>'
                    : $text,
                default => $text,
            };
        }

        return $text;
    }

    private function markEntryLinks(string $text): string
    {
        return str_replace('statamic://entry::', self::ENTRY_LINK, $text);
    }

    private function sanitizer(): HtmlSanitizer
    {
        return $this->sanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig)
                ->allowSafeElements()
                ->allowLinkSchemes(['http', 'https', 'mailto'])
                ->allowMediaSchemes(['http', 'https'])
                ->allowRelativeLinks()
                ->allowRelativeMedias()
                ->withMaxInputLength(self::MAX_INPUT_LENGTH),
        );
    }
}

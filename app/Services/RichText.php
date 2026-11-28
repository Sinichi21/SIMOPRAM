<?php

namespace App\Services;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;

class RichText
{
    private const MAX_BYTES = 60000;

    private const TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'h2', 'h3', 'h4',
        'ul', 'ol', 'li', 'blockquote', 'a', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'figure', 'figcaption', 'hr', 'span'];

    private const DISCARD = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'template', 'textarea', 'noscript'];

    /** @return list<string|Closure> */
    public static function rules(int $limit, bool $required = false): array
    {
        return ['bail', $required ? 'required' : 'nullable', 'string',
            static function (string $attribute, string $value, Closure $fail) use ($limit, $required): void {
                if (strlen($value) > self::MAX_BYTES) {
                    $fail('Ukuran format :attribute melebihi batas.');

                    return;
                }

                $isHtml = self::isHtml($value);
                $safe = $isHtml ? self::sanitize($value) : $value;
                if (strlen($safe) > self::MAX_BYTES) {
                    $fail('Ukuran format :attribute melebihi batas.');

                    return;
                }

                $text = self::normalizeText($safe, $isHtml);
                if ($required && $text === '') {
                    $fail('Kolom :attribute wajib berisi teks.');
                } elseif (mb_strlen($text) > $limit) {
                    $fail("Kolom :attribute maksimal {$limit} karakter teks.");
                }
            }];
    }

    public static function stored(?string $value): ?string
    {
        $value = trim($value ?? '');
        $isHtml = self::isHtml($value);
        $safe = $isHtml ? self::sanitize($value) : $value;

        return self::normalizeText($safe, $isHtml) === '' ? null : $safe;
    }

    public static function html(?string $value): string
    {
        $value ??= '';

        return self::isHtml($value) ? self::sanitize($value) : nl2br(e($value), false);
    }

    public static function text(?string $value): string
    {
        $value ??= '';
        $isHtml = self::isHtml($value);

        return self::normalizeText($isHtml ? self::sanitize($value) : $value, $isHtml);
    }

    private static function normalizeText(string $value, bool $isHtml): string
    {
        if ($isHtml) {
            $value = preg_replace('~<br>|</(?:p|h[234]|li|blockquote|tr|figcaption)>~', "\n", $value);
            $value = preg_replace('~</t[dh]>~', ' ', $value);
            $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return preg_replace('/^[\s\p{Z}\x{200B}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{FEFF}]+$/u', '', $value) ?? '';
    }

    public static function excerpt(?string $value, int $limit): string
    {
        return Str::limit(preg_replace('/\s+/u', ' ', self::text($value)) ?? '', $limit);
    }

    private static function isHtml(string $value): bool
    {
        return preg_match('~<(?:/?[a-z][a-z0-9:-]*(?:\s|/?>)|!--|!doctype)~i', $value) === 1;
    }

    private static function sanitize(string $input): string
    {
        $document = new DOMDocument;
        $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'.$input.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);

        return $body ? self::children($body) : '';
    }

    private static function children(DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $html .= e($child->data);
            } elseif ($child instanceof DOMElement && ! in_array($child->tagName, self::DISCARD, true)) {
                $html .= self::element($child);
            }
        }

        return $html;
    }

    private static function element(DOMElement $node): string
    {
        $tag = $node->tagName;
        if (! in_array($tag, self::TAGS, true)) {
            return self::children($node);
        }
        if ($tag === 'br' || $tag === 'hr') {
            return "<{$tag}>";
        }

        $attributes = '';
        if ($tag === 'a') {
            $url = trim($node->getAttribute('href'));
            if ($url === '' || str_contains($url, chr(92)) || preg_match('/[\x00-\x20\x7f]/', $url)
                || ! preg_match('~^(?:https?://[^/]|mailto:[^/]|/(?!/)|#[^#])~i', $url)) {
                return self::children($node);
            }
            $attributes .= ' href="'.e($url).'"';
            if ($node->getAttribute('target') === '_blank') {
                $attributes .= ' target="_blank" rel="noopener noreferrer"';
            }
        }
        foreach (match ($tag) {
            'td', 'th' => ['colspan', 'rowspan'],
            'ol' => ['start'],
            default => [],
        } as $name) {
            $value = $node->getAttribute($name);
            if (preg_match('/^[1-9]\d{0,2}$/D', $value)) {
                $attributes .= ' '.$name.'="'.$value.'"';
            }
        }
        if (in_array($tag, ['p', 'h2', 'h3', 'h4'], true)
            && in_array($node->getAttribute('data-indent'), ['1', '2', '3'], true)) {
            $attributes .= ' data-indent="'.$node->getAttribute('data-indent').'"';
        }

        $styles = [];
        foreach (explode(';', $node->getAttribute('style')) as $declaration) {
            [$property, $value] = array_pad(explode(':', strtolower(trim($declaration)), 2), 2, '');
            $property = trim($property);
            $value = trim($value);
            if ($property === 'text-align' && in_array($tag, ['p', 'h2', 'h3', 'h4'], true)
                && in_array($value, ['left', 'center', 'right', 'justify'], true)) {
                $styles[$property] = $value;
            }
            if ($tag === 'span' && in_array($property, ['color', 'background-color'], true)
                && preg_match('/^(?:#[0-9a-f]{3}|#[0-9a-f]{6}|rgb\(\d{1,3},\s*\d{1,3},\s*\d{1,3}\))$/D', $value)) {
                $styles[$property] = $value;
            }
        }
        if ($styles !== []) {
            $attributes .= ' style="'.e(implode('; ', array_map(fn ($name, $value) => "$name: $value", array_keys($styles), $styles))).'"';
        }

        return "<{$tag}{$attributes}>".self::children($node)."</{$tag}>";
    }
}

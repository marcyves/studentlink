<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Allowlist sanitizer for course and project descriptions written in the professor editor.
 * The result is stored and later rendered as HTML, so scripts cannot run.
 */
class HtmlDescription
{
    public static function sanitize(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $html = trim($html);

        if ($html === '') {
            return null;
        }

        if (! str_contains($html, '<')) {
            return $html;
        }

        $clean = trim(self::sanitizer()->sanitize($html));

        if ($clean === '' || self::isBlank($clean)) {
            return null;
        }

        return $clean;
    }

    private static function sanitizer(): HtmlSanitizer
    {
        static $sanitizer;

        return $sanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig)
                ->defaultAction(HtmlSanitizerAction::Block)
                ->allowElement('p')
                ->allowElement('br')
                ->allowElement('strong')
                ->allowElement('b')
                ->allowElement('em')
                ->allowElement('i')
                ->allowElement('h2')
                ->allowElement('h3')
                ->allowElement('ul')
                ->allowElement('ol')
                ->allowElement('li')
                ->allowElement('a', ['href'])
                ->allowLinkSchemes(['http', 'https', 'mailto'])
                ->allowRelativeLinks(false)
                ->forceHttpsUrls(false)
                ->forceAttribute('a', 'rel', 'noopener noreferrer')
                ->forceAttribute('a', 'target', '_blank')
                ->dropElement('script')
                ->dropElement('style')
                ->dropElement('iframe')
                ->dropElement('object')
                ->dropElement('embed')
                ->dropElement('svg')
                ->dropElement('math')
                ->dropElement('form')
                ->dropElement('input')
                ->dropElement('button')
                ->dropElement('textarea')
                ->dropElement('select')
                ->dropElement('option')
                ->dropElement('img')
                ->dropElement('video')
                ->dropElement('audio')
                ->dropElement('source')
                ->dropElement('canvas')
                ->dropElement('link')
                ->dropElement('meta')
                ->dropElement('base')
                ->dropElement('noscript')
                ->dropElement('template')
                ->withMaxInputLength(200_000),
        );
    }

    private static function isBlank(string $html): bool
    {
        $text = html_entity_decode(
            strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], ' ', $html)),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        );

        $text = str_replace("\u{00A0}", ' ', $text);

        return trim($text) === '';
    }
}

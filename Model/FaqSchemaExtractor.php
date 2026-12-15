<?php
/*
 * Copyright © 2026 Studio Raz. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace SR\PageBuilder\Model;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

class FaqSchemaExtractor
{
    private const CONTENT_TYPE_FAQ_ITEM = 'data-content-type="faq-item"';

    /**
     * Inspects HTML, extracts FAQ items if present, and injects FAQPage JSON-LD before </head>.
     *
     * @param string $html
     * @return string
     */
    public function processHtml(string $html): string
    {
        if ($this->hasExistingFaqSchema($html)
            || strpos($html, self::CONTENT_TYPE_FAQ_ITEM) === false
        ) {
            return $html;
        }

        $dom = $this->createDomDocument($html);
        $mainEntity = $this->extractMainEntity($dom);

        if (empty($mainEntity)) {
            return $html;
        }

        return $this->injectScriptTag($html, $this->createScriptTag($mainEntity));
    }

    /**
     * Check whether the HTML already declares an FAQPage JSON-LD schema.
     *
     * @param string $html
     * @return bool
     */
    private function hasExistingFaqSchema(string $html): bool
    {
        if (stripos($html, 'FAQPage') === false) {
            return false;
        }

        preg_match_all(
            '~<script\b(?=[^>]*\btype\s*=\s*(["\'])application/ld\+json\1)[^>]*>(.*?)</script\s*>~is',
            $html,
            $scripts,
            PREG_SET_ORDER
        );

        foreach ($scripts as $script) {
            if (preg_match('/"@type"\s*:\s*(?:"FAQPage"|\[[^\]]*"FAQPage"[^\]]*\])/i', $script[2]) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create a DOM document without corrupting UTF-8/Hebrew characters.
     *
     * @param string $html
     * @return DOMDocument
     */
    private function createDomDocument(string $html): DOMDocument
    {
        $encodedHtml = mb_encode_numericentity(
            $html,
            [0x80, 0x10FFFF, 0, 0x1FFFFF],
            'UTF-8'
        );

        $dom = new DOMDocument();
        if ($encodedHtml === '') {
            return $dom;
        }

        $internalErrors = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML($encodedHtml, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }

        return $dom;
    }

    /**
     * Extract unique FAQ questions and answers from the document.
     *
     * @param DOMDocument $dom
     * @return array
     */
    private function extractMainEntity(DOMDocument $dom): array
    {
        $xpath = new DOMXPath($dom);
        $faqNodes = $xpath->query('//*[@data-content-type="faq-item"]');

        if (!$faqNodes || $faqNodes->length === 0) {
            return [];
        }

        $mainEntity = [];
        $seenQuestions = [];

        /** @var DOMElement $faqItem */
        foreach ($faqNodes as $faqItem) {
            $question = $this->extractQuestion($xpath, $faqItem);
            if ($question === '' || isset($seenQuestions[$question])) {
                continue;
            }

            $answer = $this->extractAnswer($dom, $xpath, $faqItem);
            if ($answer === '') {
                continue;
            }

            $seenQuestions[$question] = true;
            $mainEntity[] = [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $answer
                ]
            ];
        }

        return $mainEntity;
    }

    /**
     * Extract and normalize the question text from an FAQ item.
     *
     * @param DOMXPath $xpath
     * @param DOMElement $faqItem
     * @return string
     */
    private function extractQuestion(DOMXPath $xpath, DOMElement $faqItem): string
    {
        $questionNode = $this->findFirstDescendant($xpath, $faqItem, 'question');
        if (!$questionNode) {
            return '';
        }

        return $this->normalizeText($questionNode->textContent);
    }

    /**
     * Extract and normalize the answer text from an FAQ item.
     *
     * @param DOMDocument $dom
     * @param DOMXPath $xpath
     * @param DOMElement $faqItem
     * @return string
     */
    private function extractAnswer(DOMDocument $dom, DOMXPath $xpath, DOMElement $faqItem): string
    {
        $answerNode = $this->findFirstDescendant($xpath, $faqItem, 'answer');
        if (!$answerNode) {
            return '';
        }

        $answerHtml = '';
        foreach ($answerNode->childNodes as $child) {
            $answerHtml .= $dom->saveHTML($child);
        }

        $processedAnswer = preg_replace(
            '/<\/(p|div|li|h[1-6]|td|th|tr)>/i',
            ' ',
            $answerHtml
        ) ?? $answerHtml;
        $processedAnswer = preg_replace('/<br\s*\/?>/i', ' ', $processedAnswer) ?? $processedAnswer;
        $strippedAnswer = strip_tags($processedAnswer);

        return $this->normalizeText($strippedAnswer);
    }

    /**
     * Find the first matching descendant element.
     *
     * @param DOMXPath $xpath
     * @param DOMElement $context
     * @param string $elementName
     * @return DOMNode|null
     */
    private function findFirstDescendant(
        DOMXPath $xpath,
        DOMElement $context,
        string $elementName
    ): ?DOMNode {
        $nodes = $xpath->query('.//*[@data-element="' . $elementName . '"]', $context);

        return $nodes && $nodes->length > 0 ? $nodes->item(0) : null;
    }

    /**
     * Normalize decoded text for structured data.
     *
     * @param string $text
     * @return string
     */
    private function normalizeText(string $text): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xc2\xa0", ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Build the FAQPage JSON-LD script tag.
     *
     * @param array $mainEntity
     * @return string
     */
    private function createScriptTag(array $mainEntity): string
    {
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $mainEntity
        ];

        $json = json_encode(
            $schema,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG
            | JSON_PRETTY_PRINT
            | JSON_THROW_ON_ERROR
        );

        return "<script type=\"application/ld+json\">\n" . $json . "\n</script>\n";
    }

    /**
     * Inject the script before the document head closes, with body/document fallbacks.
     *
     * @param string $html
     * @param string $scriptTag
     * @return string
     */
    private function injectScriptTag(string $html, string $scriptTag): string
    {
        $headPos = stripos($html, '</head>');
        if ($headPos !== false) {
            return substr_replace($html, $scriptTag . '</head>', $headPos, 7);
        }

        $bodyPos = stripos($html, '</body>');
        if ($bodyPos !== false) {
            return substr_replace($html, $scriptTag . '</body>', $bodyPos, 7);
        }

        return $html . "\n" . $scriptTag;
    }
}

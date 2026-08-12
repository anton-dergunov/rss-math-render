<?php

declare(strict_types=1);

final class FreshRSS_MathRender_MathHtmlRewriter
{
    public const MAX_TEX_LENGTH = 4096;
    public const MAX_EXPRESSIONS = 64;
    public const MAX_REWRITTEN_BYTES = 480000;

    private const ROOT_ID = 'freshrss-math-render-fragment-root';
    private const MATHML_NAMESPACE = 'http://www.w3.org/1998/Math/MathML';
    private const EXCLUDED_ELEMENTS = [
        'code' => true,
        'math' => true,
        'pre' => true,
        'script' => true,
        'style' => true,
        'textarea' => true,
    ];

    /** @var array<string,true> */
    private array $issueSet = [];

    public function __construct(private readonly FreshRSS_MathRender_RendererClientInterface $rendererClient)
    {
    }

    public static function mayContainMath(string $html): bool
    {
        return stripos($html, 'latex-rendered') !== false
            || strpos($html, 'data-math-render-fallback') !== false
            || strpos($html, '\\(') !== false
            || strpos($html, '\\[') !== false
            || strpos($html, '$$') !== false;
    }

    /** @return list<string> */
    public function issues(): array
    {
        $issues = array_keys($this->issueSet);
        sort($issues);
        return $issues;
    }

    public function rewrite(string $html): string
    {
        $this->issueSet = [];
        if ($html === '' || !self::mayContainMath($html)) {
            return $html;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previousErrors = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="' . self::ROOT_ID . '">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        if (!$loaded) {
            $this->recordIssue('html_parse_error');
            return $html;
        }

        $xpath = new DOMXPath($document);
        $roots = $xpath->query('//*[@id="' . self::ROOT_ID . '"]');
        $root = $roots !== false ? $roots->item(0) : null;
        if (!$root instanceof DOMElement) {
            $this->recordIssue('html_parse_error');
            return $html;
        }

        /** @var list<array<string,mixed>> $candidates */
        $candidates = [];
        /** @var list<array{node:DOMText,segments:list<array<string,mixed>>}> $textGroups */
        $textGroups = [];

        $this->collectRetryFallbacks($xpath, $candidates, $document);
        $this->collectSubstackPlaceholders($xpath, $candidates, $document);
        $this->collectTextGroups($root, $candidates, $textGroups);

        if ($candidates === []) {
            return $html;
        }

        $eligibleIndexes = [];
        $batch = [];
        foreach ($candidates as $index => &$candidate) {
            $length = strlen($candidate['tex']);
            if ($length === 0) {
                $candidate['error'] = 'empty_expression';
                continue;
            }
            if ($length > self::MAX_TEX_LENGTH) {
                $candidate['error'] = 'expression_too_long';
                continue;
            }
            if (count($batch) >= self::MAX_EXPRESSIONS) {
                $candidate['error'] = 'expression_count_limit';
                continue;
            }
            $eligibleIndexes[] = $index;
            $batch[] = ['tex' => $candidate['tex'], 'display' => $candidate['display']];
        }
        unset($candidate);

        if ($batch !== []) {
            try {
                $results = $this->rendererClient->render($batch);
                foreach ($eligibleIndexes as $batchIndex => $candidateIndex) {
                    $result = $results[$batchIndex] ?? null;
                    if (!is_array($result) || ($result['ok'] ?? false) !== true) {
                        $candidates[$candidateIndex]['error'] = is_array($result) && is_string($result['error'] ?? null)
                            ? $result['error']
                            : 'invalid_response';
                        continue;
                    }
                    $mathNode = $this->parseMathml($document, (string)$result['mathml']);
                    if ($mathNode === null) {
                        $candidates[$candidateIndex]['error'] = 'invalid_mathml';
                        continue;
                    }
                    $candidates[$candidateIndex]['mathNode'] = $mathNode;
                }
            } catch (FreshRSS_MathRender_RendererException $error) {
                foreach ($eligibleIndexes as $candidateIndex) {
                    $candidates[$candidateIndex]['error'] = $error->category;
                }
            } catch (Throwable) {
                foreach ($eligibleIndexes as $candidateIndex) {
                    $candidates[$candidateIndex]['error'] = 'renderer_unavailable';
                }
            }
        }

        $growthBudget = max(0, self::MAX_REWRITTEN_BYTES - strlen($html));
        foreach ($candidates as &$candidate) {
            if (isset($candidate['mathNode']) && $candidate['mathNode'] instanceof DOMElement) {
                $estimated = strlen($document->saveHTML($candidate['mathNode']) ?: '') + 180;
                $growth = max(0, $estimated - (int)$candidate['sourceLength']);
                if ($growth > $growthBudget) {
                    unset($candidate['mathNode']);
                    $candidate['error'] = 'output_size_limit';
                } else {
                    $growthBudget -= $growth;
                }
            }
            if (isset($candidate['error'])) {
                $this->recordIssue((string)$candidate['error']);
            }

            // Retry metadata contains a second, base64-encoded copy of the TeX.
            // Drop only that metadata when it would consume the article budget;
            // keeping the visible source always takes priority.
            if (!isset($candidate['mathNode'])) {
                $withRetry = $this->candidateNode($document, $candidate);
                $estimated = strlen($document->saveHTML($withRetry) ?: '');
                $growth = max(0, $estimated - (int)$candidate['sourceLength']);
                if ($growth > $growthBudget) {
                    $candidate['forceNoRetry'] = true;
                    $withoutRetry = $this->candidateNode($document, $candidate);
                    $estimated = strlen($document->saveHTML($withoutRetry) ?: '');
                    $growth = max(0, $estimated - (int)$candidate['sourceLength']);
                }
                $growthBudget = max(0, $growthBudget - $growth);
            }
        }
        unset($candidate);

        foreach ($candidates as $index => $candidate) {
            if (($candidate['kind'] ?? '') === 'text') {
                continue;
            }
            $target = $candidate['target'] ?? null;
            if (!$target instanceof DOMNode || $target->parentNode === null) {
                continue;
            }
            $target->parentNode->replaceChild($this->candidateNode($document, $candidate), $target);
        }

        foreach ($textGroups as $group) {
            if ($group['node']->parentNode === null) {
                continue;
            }
            $fragment = $document->createDocumentFragment();
            foreach ($group['segments'] as $segment) {
                if (($segment['type'] ?? '') === 'text') {
                    $fragment->appendChild($document->createTextNode((string)$segment['value']));
                } else {
                    $fragment->appendChild($this->candidateNode($document, $candidates[(int)$segment['candidate']]));
                }
            }
            $group['node']->parentNode->replaceChild($fragment, $group['node']);
        }

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $document->saveHTML($child) ?: '';
        }

        $absoluteLimit = max(self::MAX_REWRITTEN_BYTES, strlen($html));
        if ($output === '' || strlen($output) > $absoluteLimit) {
            $this->recordIssue('output_size_limit');
            return $html;
        }

        return $output;
    }

    /** @param list<array<string,mixed>> $candidates */
    private function collectRetryFallbacks(DOMXPath $xpath, array &$candidates, DOMDocument $document): void
    {
        $nodes = $xpath->query('//*[@data-math-render-fallback="1"][@data-math-render-retry="1"][@data-math-render-tex]');
        if ($nodes === false) {
            return;
        }
        foreach (iterator_to_array($nodes) as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $tex = base64_decode($node->getAttribute('data-math-render-tex'), true);
            if (!is_string($tex)) {
                $this->recordIssue('invalid_fallback_source');
                continue;
            }
            $candidates[] = [
                'kind' => 'fallback',
                'target' => $node,
                'tex' => $tex,
                'display' => $node->getAttribute('data-math-render-display') === 'block',
                'sourceLength' => strlen($document->saveHTML($node) ?: ''),
            ];
        }
    }

    /** @param list<array<string,mixed>> $candidates */
    private function collectSubstackPlaceholders(DOMXPath $xpath, array &$candidates, DOMDocument $document): void
    {
        $nodes = $xpath->query(
            '//*[@data-attrs]['
            . 'contains(concat(" ", normalize-space(@class), " "), " latex-rendered ")'
            . ' or contains(concat(" ", normalize-space(@data-sanitized-class), " "), " latex-rendered ")'
            . ']'
        );
        if ($nodes === false) {
            return;
        }
        foreach (iterator_to_array($nodes) as $node) {
            if (!$node instanceof DOMElement || $this->hasExcludedAncestor($node, true)) {
                continue;
            }
            $decoded = json_decode($node->getAttribute('data-attrs'), true);
            if (!is_array($decoded)) {
                $this->recordIssue('placeholder_json');
                continue;
            }
            $tex = $decoded['persistentExpression'] ?? $decoded['expression'] ?? null;
            if (!is_string($tex) || trim($tex) === '') {
                $this->recordIssue('placeholder_expression');
                continue;
            }
            $component = $node->getAttribute('data-component-name');
            $candidates[] = [
                'kind' => 'placeholder',
                'target' => $node,
                'tex' => trim($tex),
                'display' => $component === 'LatexBlockToDOM' || strtolower($node->tagName) === 'div',
                'sourceLength' => strlen($document->saveHTML($node) ?: ''),
            ];
        }
    }

    /**
     * @param list<array<string,mixed>> $candidates
     * @param list<array{node:DOMText,segments:list<array<string,mixed>>}> $textGroups
     */
    private function collectTextGroups(DOMNode $node, array &$candidates, array &$textGroups): void
    {
        if ($node instanceof DOMElement && $this->isExcludedElement($node)) {
            return;
        }
        if ($node instanceof DOMText) {
            $segments = $this->parseDelimitedText($node->nodeValue ?? '');
            if ($segments === null) {
                return;
            }
            $mapped = [];
            foreach ($segments as $segment) {
                if ($segment['type'] === 'text') {
                    $mapped[] = $segment;
                    continue;
                }
                $candidateIndex = count($candidates);
                $candidates[] = [
                    'kind' => 'text',
                    'tex' => $segment['tex'],
                    'display' => $segment['display'],
                    'sourceLength' => strlen($segment['raw']),
                ];
                $mapped[] = ['type' => 'formula', 'candidate' => $candidateIndex];
            }
            $textGroups[] = ['node' => $node, 'segments' => $mapped];
            return;
        }

        // Snapshot the list because later processing replaces nodes.
        foreach (iterator_to_array($node->childNodes) as $child) {
            $this->collectTextGroups($child, $candidates, $textGroups);
        }
    }

    /** @return list<array<string,mixed>>|null */
    private function parseDelimitedText(string $text): ?array
    {
        $openers = [
            ['open' => '\\[', 'close' => '\\]', 'display' => true],
            ['open' => '\\(', 'close' => '\\)', 'display' => false],
            ['open' => '$$', 'close' => '$$', 'display' => true],
        ];
        $segments = [];
        $searchOffset = 0;
        $emittedOffset = 0;
        $found = false;
        $length = strlen($text);

        while ($searchOffset < $length) {
            $match = null;
            foreach ($openers as $opener) {
                $position = strpos($text, $opener['open'], $searchOffset);
                if ($position !== false && ($match === null || $position < $match['position'])) {
                    $match = $opener + ['position' => $position];
                }
            }
            if ($match === null) {
                break;
            }
            $texStart = $match['position'] + strlen($match['open']);
            $closePosition = strpos($text, $match['close'], $texStart);
            if ($closePosition === false) {
                $searchOffset = $texStart;
                continue;
            }
            $tex = substr($text, $texStart, $closePosition - $texStart);
            if (trim($tex) === '') {
                $searchOffset = $closePosition + strlen($match['close']);
                continue;
            }
            if ($match['position'] > $emittedOffset) {
                $segments[] = ['type' => 'text', 'value' => substr($text, $emittedOffset, $match['position'] - $emittedOffset)];
            }
            $end = $closePosition + strlen($match['close']);
            $segments[] = [
                'type' => 'formula',
                'tex' => trim($tex),
                'display' => $match['display'],
                'raw' => substr($text, $match['position'], $end - $match['position']),
            ];
            $searchOffset = $end;
            $emittedOffset = $end;
            $found = true;
        }

        if (!$found) {
            return null;
        }
        if ($emittedOffset < $length) {
            $segments[] = ['type' => 'text', 'value' => substr($text, $emittedOffset)];
        }
        return $segments;
    }

    /** @param array<string,mixed> $candidate */
    private function candidateNode(DOMDocument $document, array $candidate): DOMNode
    {
        if (isset($candidate['mathNode']) && $candidate['mathNode'] instanceof DOMElement) {
            $wrapper = $document->createElement($candidate['display'] ? 'div' : 'span');
            $wrapper->setAttribute('class', $candidate['display'] ? 'math-rendered math-rendered-display' : 'math-rendered');
            $wrapper->setAttribute('data-math-rendered', '1');
            if ($candidate['display']) {
                $wrapper->setAttribute('style', 'max-width:100%;overflow-x:auto;overflow-y:hidden');
            }
            $wrapper->appendChild($candidate['mathNode']);
            return $wrapper;
        }

        $error = (string)($candidate['error'] ?? 'renderer_unavailable');
        $retry = !($candidate['forceNoRetry'] ?? false)
            && in_array($error, ['curl_unavailable', 'invalid_mathml', 'invalid_response', 'renderer_unavailable', 'request_encoding'], true);
        $tex = (string)$candidate['tex'];
        $visibleTex = $tex;
        if (strlen($visibleTex) > self::MAX_TEX_LENGTH) {
            $visibleTex = substr($visibleTex, 0, self::MAX_TEX_LENGTH) . "\n[formula truncated: limit exceeded]";
            $retry = false;
        }

        $wrapper = $document->createElement($candidate['display'] ? 'div' : 'span');
        $wrapper->setAttribute('class', 'math-render-fallback');
        $wrapper->setAttribute('data-math-render-fallback', '1');
        $wrapper->setAttribute('data-math-render-display', $candidate['display'] ? 'block' : 'inline');
        $wrapper->setAttribute('data-math-render-retry', $retry ? '1' : '0');
        if ($retry) {
            $wrapper->setAttribute('data-math-render-tex', base64_encode($tex));
        }
        $wrapper->appendChild($document->createTextNode(
            $candidate['display'] ? '\\[' . $visibleTex . '\\]' : '\\(' . $visibleTex . '\\)'
        ));
        return $wrapper;
    }

    private function parseMathml(DOMDocument $target, string $mathml): ?DOMElement
    {
        if ($mathml === '' || strlen($mathml) > 131072) {
            return null;
        }
        $source = new DOMDocument('1.0', 'UTF-8');
        $previousErrors = libxml_use_internal_errors(true);
        $loaded = $source->loadXML($mathml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        $root = $source->documentElement;
        if (!$loaded || !$root instanceof DOMElement || $root->localName !== 'math' || $root->namespaceURI !== self::MATHML_NAMESPACE) {
            return null;
        }

        foreach ($source->getElementsByTagName('*') as $element) {
            if (!$element instanceof DOMElement || $element->namespaceURI !== self::MATHML_NAMESPACE) {
                return null;
            }
            if (in_array(strtolower($element->localName), ['annotation-xml', 'script'], true)) {
                return null;
            }
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->localName);
                $value = strtolower($attribute->value);
                if (str_starts_with($name, 'on') || in_array($name, ['href', 'src'], true)) {
                    return null;
                }
                if (str_contains($value, 'javascript:') || str_contains($value, 'data:') || str_contains($value, 'url(') || str_contains($value, 'expression(')) {
                    return null;
                }
            }
        }

        $imported = $target->importNode($root, true);
        return $imported instanceof DOMElement ? $imported : null;
    }

    private function isExcludedElement(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        if (isset(self::EXCLUDED_ELEMENTS[$tag])) {
            return true;
        }
        if ($element->hasAttribute('data-math-rendered') || $element->hasAttribute('data-math-render-fallback')) {
            return true;
        }
        return str_contains(' ' . $element->getAttribute('class') . ' ', ' latex-rendered ')
            || str_contains(' ' . $element->getAttribute('data-sanitized-class') . ' ', ' latex-rendered ');
    }

    private function hasExcludedAncestor(DOMNode $node, bool $allowSelfPlaceholder = false): bool
    {
        $current = $allowSelfPlaceholder ? $node->parentNode : $node;
        while ($current instanceof DOMElement) {
            if ($this->isExcludedElement($current)) {
                return true;
            }
            $current = $current->parentNode;
        }
        return false;
    }

    private function recordIssue(string $category): void
    {
        $category = preg_replace('/[^a-z0-9_\-]/i', '_', $category) ?: 'unknown';
        $this->issueSet[$category] = true;
    }
}

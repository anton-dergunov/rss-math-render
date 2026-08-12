<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/RendererClient.php';
require_once __DIR__ . '/lib/MathHtmlRewriter.php';

final class MathRenderExtension extends Minz_Extension
{
    private const HOOK_PRIORITY = 100;

    private ?FreshRSS_MathRender_RendererClientInterface $rendererClient = null;

    public function init(): void
    {
        parent::init();

        // These hooks run after FreshRSS's optional complete-content replacement.
        $this->registerHook('entry_before_add', [$this, 'rewriteEntry'], self::HOOK_PRIORITY);
        $this->registerHook('entry_before_update', [$this, 'rewriteEntry'], self::HOOK_PRIORITY);

        // This also repairs older stored entries in Google Reader/Fever responses.
        $this->registerHook('entry_before_display', [$this, 'rewriteEntry'], self::HOOK_PRIORITY);
    }

    public function rewriteEntry(FreshRSS_Entry $entry): FreshRSS_Entry
    {
        // Rewrite only the stored body. content() defaults to appending generated
        // enclosure markup, which must not be persisted back into the entry.
        $html = $entry->content(false);
        if ($html === '' || !FreshRSS_MathRender_MathHtmlRewriter::mayContainMath($html)) {
            return $entry;
        }

        try {
            $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($this->rendererClient());
            $rewritten = $rewriter->rewrite($html);
            if ($rewritten !== $html) {
                $entry->_content($rewritten);
            }

            $issues = $rewriter->issues();
            if ($issues !== []) {
                $entryId = method_exists($entry, 'id') ? (string)$entry->id() : 'unknown';
                $feedId = method_exists($entry, 'feedId') ? (string)$entry->feedId() : 'unknown';
                Minz_Log::warning(sprintf(
                    'MathRender: entry=%s feed=%s categories=%s',
                    $entryId,
                    $feedId,
                    implode(',', $issues)
                ));
            }
        } catch (Throwable $error) {
            // Formula processing must never cause FreshRSS to discard an entry.
            $entryId = method_exists($entry, 'id') ? (string)$entry->id() : 'unknown';
            $feedId = method_exists($entry, 'feedId') ? (string)$entry->feedId() : 'unknown';
            Minz_Log::warning(sprintf(
                'MathRender: entry=%s feed=%s categories=unexpected_failure type=%s',
                $entryId,
                $feedId,
                get_class($error)
            ));
        }

        return $entry;
    }

    private function rendererClient(): FreshRSS_MathRender_RendererClientInterface
    {
        if ($this->rendererClient === null) {
            $baseUrl = getenv('MATH_RENDERER_URL');
            if (!is_string($baseUrl) || trim($baseUrl) === '') {
                $baseUrl = 'http://math-renderer:3000';
            }
            $this->rendererClient = new FreshRSS_MathRender_HttpRendererClient($baseUrl, 2000);
        }

        return $this->rendererClient;
    }
}

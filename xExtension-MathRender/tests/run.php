<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/RendererClient.php';
require_once __DIR__ . '/../lib/MathHtmlRewriter.php';

final class TestFailure extends RuntimeException
{
}

final class FakeRenderer implements FreshRSS_MathRender_RendererClientInterface
{
    /** @var list<list<array{tex:string,display:bool}>> */
    public array $calls = [];

    public function __construct(private string $mode = 'success')
    {
    }

    public function render(array $expressions): array
    {
        $this->calls[] = $expressions;
        if ($this->mode === 'unavailable') {
            throw new FreshRSS_MathRender_RendererException('renderer_unavailable');
        }
        if ($this->mode === 'invalid_mathml') {
            return array_map(static fn(array $expression): array => [
                'ok' => true,
                'mathml' => '<script>alert(1)</script>',
            ], $expressions);
        }
        if ($this->mode === 'parse_error') {
            return array_map(static fn(array $expression): array => [
                'ok' => false,
                'error' => 'parse_error',
            ], $expressions);
        }

        return array_map(static function (array $expression): array {
            $display = $expression['display'] ? 'block' : 'inline';
            $escaped = htmlspecialchars($expression['tex'], ENT_QUOTES | ENT_XML1, 'UTF-8');
            return [
                'ok' => true,
                'mathml' => '<math xmlns="http://www.w3.org/1998/Math/MathML" display="' . $display . '"><mtext>' . $escaped . '</mtext></math>',
            ];
        }, $expressions);
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new TestFailure($message);
    }
}

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new TestFailure($message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    assertTrue(str_contains($haystack, $needle), $message . "\nMissing: " . $needle . "\nOutput: " . $haystack);
}

function test(string $name, callable $callback): void
{
    try {
        $callback();
        fwrite(STDOUT, "PASS {$name}\n");
    } catch (Throwable $error) {
        fwrite(STDERR, "FAIL {$name}: {$error->getMessage()}\n");
        throw $error;
    }
}

$repoRoot = dirname(__DIR__, 2);

test('no-math content is byte-identical and makes no request', function (): void {
    $renderer = new FakeRenderer();
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($renderer);
    $input = '<p title="unchanged &amp; exact">No formulas here.</p>';
    assertSameValue($input, $rewriter->rewrite($input), 'No-math HTML changed');
    assertSameValue([], $renderer->calls, 'Renderer was called for no-math HTML');
});

test('reference Substack placeholders recover both exact expressions', function () use ($repoRoot): void {
    $renderer = new FakeRenderer();
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($renderer);
    $input = (string)file_get_contents($repoRoot . '/fixtures/substack-reference-fragment.html');
    $output = $rewriter->rewrite($input);
    assertSameValue(1, count($renderer->calls), 'Expected one batched renderer call');
    assertSameValue(2, count($renderer->calls[0]), 'Expected two expressions in the batch');
    assertSameValue("P(m \\text{ beats } m') =\n\\frac{1}{1 + e^{\\xi_{m'} - \\xi_m}}", $renderer->calls[0][0]['tex'], 'First expression changed');
    assertSameValue("\\mathrm{rank}(m) =\n1 +\n\\sum_{m' \\in [M]}\n\\mathbf{1}\\{\\xi_{m'} > \\xi_m\\}", $renderer->calls[0][1]['tex'], 'Second expression changed');
    assertSameValue(2, substr_count($output, 'data-math-rendered="1"'), 'Expected two rendered wrappers');
    assertSameValue(2, substr_count($output, '<math'), 'Expected two MathML roots');
    assertTrue(!str_contains($output, 'latex-rendered'), 'Empty placeholders remain');
});

test('standard delimiters render while excluded tags and currency stay intact', function () use ($repoRoot): void {
    $renderer = new FakeRenderer();
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($renderer);
    $input = (string)file_get_contents($repoRoot . '/fixtures/delimiters-fragment.html');
    $output = $rewriter->rewrite($input);
    assertSameValue(3, count($renderer->calls[0]), 'Wrong number of delimiter formulas');
    assertContains('$19.99 and $25.00', $output, 'Currency was modified');
    assertContains('\\[do_not_render\\]', $output, 'Preformatted TeX was modified');
    assertContains('\\(also_do_not_render\\)', $output, 'Code TeX was modified');
    assertSameValue(4, substr_count($output, '<math'), 'Existing MathML or rendered results were lost');
});

test('malformed placeholder JSON leaves an otherwise unchanged article intact', function (): void {
    $renderer = new FakeRenderer();
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($renderer);
    $input = '<div class="latex-rendered" data-attrs="not-json"></div>';
    assertSameValue($input, $rewriter->rewrite($input), 'Malformed placeholder changed');
    assertSameValue(['placeholder_json'], $rewriter->issues(), 'Missing JSON issue category');
});

test('FreshRSS sanitized-class placeholders are recognized after feed sanitization', function (): void {
    $attrs = htmlspecialchars(json_encode(['persistentExpression' => 'x^2'], JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $input = '<div data-sanitized-class="publisher latex-rendered block" data-component-name="LatexBlockToDOM" data-attrs="' . $attrs . '"></div>';
    $renderer = new FakeRenderer();
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($renderer);
    $output = $rewriter->rewrite($input);
    assertSameValue('x^2', $renderer->calls[0][0]['tex'], 'Sanitized placeholder expression was not recovered');
    assertContains('<math', $output, 'Sanitized placeholder was not rendered');
});

test('renderer outage creates visible retryable TeX and a later call repairs it', function () use ($repoRoot): void {
    $input = (string)file_get_contents($repoRoot . '/fixtures/substack-reference-fragment.html');
    $offline = new FreshRSS_MathRender_MathHtmlRewriter(new FakeRenderer('unavailable'));
    $fallback = $offline->rewrite($input);
    assertSameValue(2, substr_count($fallback, 'data-math-render-fallback="1"'), 'Fallback wrappers missing');
    assertSameValue(2, substr_count($fallback, 'data-math-render-retry="1"'), 'Fallbacks are not retryable');
    assertContains('\\[P(m \\text{ beats } m\')', $fallback, 'Formula source is not visible');

    $online = new FreshRSS_MathRender_MathHtmlRewriter(new FakeRenderer());
    $repaired = $online->rewrite($fallback);
    assertSameValue(2, substr_count($repaired, 'data-math-rendered="1"'), 'Retry did not render both formulas');
    assertTrue(!str_contains($repaired, 'data-math-render-fallback'), 'Fallback remained after successful retry');
});

test('invalid MathML cannot inject markup', function (): void {
    $input = '<p>\\(x\\)</p>';
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter(new FakeRenderer('invalid_mathml'));
    $output = $rewriter->rewrite($input);
    assertTrue(!str_contains($output, '<script'), 'Untrusted renderer markup was imported');
    assertContains('data-math-render-fallback="1"', $output, 'Unsafe response did not fall back');
    assertSameValue(['invalid_mathml'], $rewriter->issues(), 'Wrong issue category');
});

test('publisher expression cannot inject markup through MathML or fallback', function (): void {
    $payload = '</mtext><script>alert(1)</script><mtext>';
    $attrs = htmlspecialchars(json_encode(['persistentExpression' => $payload], JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $input = '<div class="latex-rendered" data-component-name="LatexBlockToDOM" data-attrs="' . $attrs . '"></div>';
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter(new FakeRenderer());
    $output = $rewriter->rewrite($input);
    assertTrue(!str_contains($output, '<script>alert'), 'Publisher payload injected a script element');
    assertContains('&lt;script&gt;alert', $output, 'Publisher payload was not preserved as escaped math text');
});

test('deterministic parse errors stay visible without repeated retry metadata', function (): void {
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter(new FakeRenderer('parse_error'));
    $output = $rewriter->rewrite('<p>\\(\\frac{\\)</p>');
    assertContains('data-math-render-fallback="1"', $output, 'Parse error fallback missing');
    assertContains('data-math-render-retry="0"', $output, 'Parse error should not be retried on every display');
    assertContains('\\(\\frac{\\)', $output, 'Invalid source is not visible');
});

test('expression length and count limits never leave Substack placeholders blank', function (): void {
    $placeholder = static function (string $tex): string {
        $attrs = htmlspecialchars(json_encode(['persistentExpression' => $tex], JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return '<div class="latex-rendered" data-component-name="LatexBlockToDOM" data-attrs="' . $attrs . '"></div>';
    };
    $input = $placeholder(str_repeat('x', 4097));
    for ($i = 0; $i < 65; $i++) {
        $input .= $placeholder('x_' . $i);
    }
    $renderer = new FakeRenderer();
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter($renderer);
    $output = $rewriter->rewrite($input);
    assertSameValue(64, count($renderer->calls[0]), 'Batch limit was not enforced');
    assertTrue(!str_contains($output, 'latex-rendered'), 'A limited placeholder was left blank');
    assertContains('[formula truncated: limit exceeded]', $output, 'Over-length formula was not made visible');
    assertContains('\\[x_64\\]', $output, 'Over-count formula was not made visible');
    assertSameValue(['expression_count_limit', 'expression_too_long'], $rewriter->issues(), 'Wrong limit issue categories');
});

test('large articles prefer visible source over size-expensive retry metadata', function (): void {
    $tex = str_repeat('x', 3000);
    $attrs = htmlspecialchars(json_encode(['persistentExpression' => $tex], JSON_THROW_ON_ERROR), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $placeholder = '<div class="latex-rendered" data-component-name="LatexBlockToDOM" data-attrs="' . $attrs . '"></div>';
    $input = '<p>' . str_repeat('padding ', 59300) . '</p>' . $placeholder;
    assertTrue(strlen($input) < FreshRSS_MathRender_MathHtmlRewriter::MAX_REWRITTEN_BYTES, 'Test fixture already exceeds the target');
    $rewriter = new FreshRSS_MathRender_MathHtmlRewriter(new FakeRenderer('unavailable'));
    $output = $rewriter->rewrite($input);
    assertTrue(!str_contains($output, 'latex-rendered'), 'Large-article placeholder stayed blank');
    assertContains('data-math-render-fallback="1"', $output, 'Large-article visible fallback is missing');
    assertContains('data-math-render-retry="0"', $output, 'Retry metadata should have been dropped near the size limit');
    assertTrue(strlen($output) <= FreshRSS_MathRender_MathHtmlRewriter::MAX_REWRITTEN_BYTES, 'Large rewritten article exceeds the target');
});

fwrite(STDOUT, "All PHP rewriter tests passed.\n");

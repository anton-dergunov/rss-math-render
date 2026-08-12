const expectedMode = process.argv[2];
let input = '';
for await (const chunk of process.stdin) input += chunk;

const payload = JSON.parse(input);
const contents = (payload.items ?? [])
  .map((item) => item?.summary?.content ?? item?.content?.content ?? '')
  .filter(Boolean);
const combined = contents.join('\n');

function requireCondition(condition, message) {
  if (!condition) throw new Error(`${message}\nAPI content:\n${combined}`);
}

if (expectedMode === 'rendered') {
  requireCondition((combined.match(/<math\b/g) ?? []).length >= 2, 'Expected at least two MathML roots');
  requireCondition(!combined.includes('latex-rendered'), 'An empty publisher placeholder remains');
} else if (expectedMode === 'fallback') {
  requireCondition(combined.includes('data-math-render-fallback="1"'), 'Visible fallback wrapper is missing');
  requireCondition(combined.includes('\\['), 'Visible TeX delimiters are missing');
  requireCondition(!combined.includes('latex-rendered'), 'The original blank placeholder remains');
} else if (expectedMode === 'repaired') {
  requireCondition(combined.includes('<math'), 'Fallback was not repaired to MathML');
  requireCondition(!combined.includes('data-math-render-fallback'), 'Fallback metadata remains after repair');
} else {
  throw new Error(`Unknown expected mode: ${expectedMode}`);
}


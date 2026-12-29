<?php declare(strict_types=1);

use AIAccess\Http;
use AIAccess\Mcp\{ContextCache, CostMeter, Sandbox, TextGenerator, TextTools};
use AIAccess\Provider\Gemini;
use Mcp\Schema\Content\TextContent;
use Mcp\Server\Capability\Discovery\Discoverer;
use Mcp\Server\Capability\Formatter\ToolResultFormatter;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$tools = (new Discoverer)->discover(__DIR__ . '/..', ['src'])->getTools();


test('all tools are discovered', function () use ($tools) {
	$names = array_keys($tools);
	sort($names);
	Assert::same([
		'generate_image', 'generate_text', 'get_image_batch', 'get_text_batch', 'submit_image_batch', 'submit_text_batch',
	], $names);
});


test('generate_text says what it costs and how files reach the model', function () use ($tools) {
	$tool = $tools['generate_text']->tool;
	Assert::same('Ask another AI model', $tool->title);
	Assert::same([false, false, false, true], [
		$tool->annotations?->readOnlyHint,
		$tool->annotations?->destructiveHint,
		$tool->annotations?->idempotentHint,
		$tool->annotations?->openWorldHint,
	]);
	Assert::contains('explicit consent', (string) $tool->description);
	Assert::contains('<file path="PATH AS GIVEN">', (string) $tool->description);
});


test('schema', function () use ($tools) {
	$schema = json_decode((string) json_encode($tools['generate_text']->tool->inputSchema), associative: true);
	Assert::same(['prompt'], $schema['required']);
	Assert::same(['none', 'low', 'medium', 'high', null], $schema['properties']['effort']['enum']);
	Assert::same('array', $schema['properties']['files']['type']);
	Assert::same('array', $schema['properties']['context']['type']);
});


function createTextTools(string $answer, string $dir): TextTools
{
	$http = new FakeHttp([new Http\Response(200, [], [
		'candidates' => [['content' => ['parts' => [['text' => $answer]], 'role' => 'model'], 'finishReason' => 'STOP']],
	])]);
	return new TextTools(new TextGenerator(
		['gemini-' => static fn() => new Gemini\Client('key', $http)],
		new Sandbox([], [$dir]),
		new CostMeter([]),
		new ContextCache,
		'gemini-x',
		'gemini-x',
	));
}


test('the result is a description followed by the answer as it is', function () {
	$answer = "## Title\n\nA \"quoted\" line";
	$content = (new ToolResultFormatter)->format(createTextTools($answer, getTempDir())->generateText('x'));
	Assert::count(2, $content);
	Assert::type(TextContent::class, $content[0]);
	Assert::contains('"conversation"', $content[0]->text);
	Assert::true(json_decode($content[0]->text, associative: true)['untrustedContent']);
	Assert::notContains('Title', $content[0]->text);
	Assert::type(TextContent::class, $content[1]);
	Assert::same($answer, $content[1]->text);
});


test('an answer written to a file leaves only the description', function () {
	$dir = getTempDir();
	$content = (new ToolResultFormatter)->format(createTextTools('hello', $dir)->generateText('x', outputFile: "$dir/answer.md"));
	Assert::count(1, $content);
	Assert::type(TextContent::class, $content[0]);
	Assert::contains('"outputFile"', $content[0]->text);
	Assert::notContains('untrustedContent', $content[0]->text);
	Assert::notContains('hello', $content[0]->text);
});

<?php declare(strict_types=1);

/**
 * Has an answer written to the given file and checked by a schema that refers to itself, which exhausts the memory.
 */

use AIAccess\Http;
use AIAccess\Mcp\{ContextCache, CostMeter, Sandbox, TextGenerator};
use AIAccess\Provider\Gemini;

require __DIR__ . '/../bootstrap.php';


$file = $_SERVER['argv'][1];
$http = new FakeHttp([new Http\Response(200, [], [
	'candidates' => [['content' => ['parts' => [['text' => '{"a": 1}']], 'role' => 'model'], 'finishReason' => 'STOP']],
])]);
$generator = new TextGenerator(
	['gemini-' => static fn() => new Gemini\Client('key', $http)],
	new Sandbox([], [dirname($file)]),
	new CostMeter([]),
	new ContextCache,
	'gemini-x',
	'gemini-x',
);
$generator->generate('x', responseSchema: ['$ref' => '#'], outputFile: $file);

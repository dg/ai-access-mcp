<?php declare(strict_types=1);

/**
 * Test: the configuration of the server by environment variables.
 */

use Tester\Assert;

require __DIR__ . '/bootstrap.php';


/**
 * Runs the server with the given variables and returns its answers by request id and its stderr.
 * @param  array<string, string>  $env
 * @param  list<array<string, mixed>>  $requests
 * @param  list<string>  $options  of PHP
 * @return array{array<int, array<string, mixed>>, string}
 */
function runServer(array $env, array $requests = [], array $options = []): array
{
	$inherited = array_filter(
		getenv(),
		fn(string $name) => !preg_match('~^(GEMINI|OPENAI)_API_KEY|^AI_ACCESS_~', $name),
		ARRAY_FILTER_USE_KEY,
	);
	$process = proc_open(
		[PHP_BINARY, ...$options, __DIR__ . '/../server.php'],
		[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
		$pipes,
		// curl does not know such a proxy, so no call gets out
		env_vars: $env + ['https_proxy' => 'none://127.0.0.1'] + $inherited,
	);
	Assert::type('resource', $process);

	$requests = [
		['id' => 1, 'method' => 'initialize', 'params' => [
			'protocolVersion' => '2025-06-18',
			'capabilities' => [],
			'clientInfo' => ['name' => 'test', 'version' => '1.0'],
		]],
		['method' => 'notifications/initialized'],
		['id' => 2, 'method' => 'tools/list'],
		...$requests,
	];
	foreach ($requests as $request) {
		fwrite($pipes[0], json_encode(['jsonrpc' => '2.0'] + $request) . "\n");
	}
	fclose($pipes[0]);

	$answers = [];
	foreach (explode("\n", trim((string) stream_get_contents($pipes[1]))) as $line) {
		$answer = json_decode($line, associative: true);
		if (isset($answer['id'])) {
			$answers[$answer['id']] = $answer;
		}
	}
	$errors = (string) stream_get_contents($pipes[2]);
	proc_close($process);
	return [$answers, $errors];
}


/**
 * @param  array<string, string>  $env
 * @return array{list<string>, string}  names of the tools and the stderr
 */
function listTools(array $env): array
{
	[$answers, $errors] = runServer($env);
	$tools = array_column($answers[2]['result']['tools'] ?? [], 'name');
	sort($tools);
	return [$tools, $errors];
}


$dir = getTempDir();
mkdir("$dir/keys");
file_put_contents("$dir/keys/gemini.txt", "fake-key\n");


test('the key itself in a variable activates the provider', function () {
	Assert::same(
		[['generate_image', 'generate_text', 'get_image_batch', 'submit_image_batch'], ''],
		listTools(['OPENAI_API_KEY' => 'fake-key']),
	);
	Assert::same(
		[['generate_text', 'get_text_batch', 'submit_text_batch'], ''],
		listTools(['GEMINI_API_KEY' => 'fake-key']),
	);
});


test('a key file activates the provider', function () use ($dir) {
	Assert::same(
		[['generate_text', 'get_text_batch', 'submit_text_batch'], ''],
		listTools(['GEMINI_API_KEY_FILE' => "$dir/keys/gemini.txt"]),
	);
});


test('an unreadable key file is reported at start', function () use ($dir) {
	[$tools, $errors] = listTools(['OPENAI_API_KEY_FILE' => "$dir/keys/missing.txt"]);
	Assert::same(['generate_image', 'generate_text', 'get_image_batch', 'submit_image_batch'], $tools);
	Assert::match("[ai-access] WARNING: OPENAI_API_KEY_FILE names '%a%missing.txt', which is not a readable file.", trim($errors));
});


test('the default model belongs to a provider that has a key, a batch takes one of Gemini', function () use ($dir) {
	$openAi = ['OPENAI_API_KEY_FILE' => "$dir/keys/missing-openai.txt"];
	$gemini = ['GEMINI_API_KEY_FILE' => "$dir/keys/missing-gemini.txt"];
	$text = ['name' => 'generate_text', 'arguments' => ['prompt' => 'Hello']];
	$batch = ['name' => 'submit_text_batch', 'arguments' => ['requests' => [['prompt' => 'Hello', 'outputFile' => "$dir/a.txt"]]]];
	$cases = [
		[$openAi, $text, 'missing-openai.txt'],
		[$gemini, $text, 'missing-gemini.txt'],
		[$openAi + $gemini, $text, 'missing-gemini.txt'],
		[$openAi + $gemini + ['AI_ACCESS_TEXT_MODEL' => 'gpt-x'], $text, 'missing-openai.txt'],
		[$openAi + $gemini + ['AI_ACCESS_TEXT_MODEL' => 'gpt-x'], $batch, 'missing-gemini.txt'],
	];
	foreach ($cases as [$env, $params, $file]) {
		[$answers] = runServer($env, [['id' => 3, 'method' => 'tools/call', 'params' => $params]]);
		Assert::same("Cannot read the API key from '$dir/keys/$file'.", $answers[3]['result']['content'][0]['text']);
	}
});


test('no tool without a key', function () {
	[$tools, $errors] = listTools([]);
	Assert::same([], $tools);
	Assert::contains('no provider is configured', $errors);
});


test('the directory of a key file is denied even when the variable holds the key', function () use ($dir) {
	[$answers] = runServer(
		[
			'GEMINI_API_KEY' => 'fake-key',
			'GEMINI_API_KEY_FILE' => "$dir/keys/gemini.txt",
			'AI_ACCESS_READ_ROOTS' => $dir,
		],
		[['id' => 3, 'method' => 'tools/call', 'params' => [
			'name' => 'generate_text',
			'arguments' => ['prompt' => 'Hello', 'files' => ["$dir/keys/gemini.txt"]],
		]]],
	);
	Assert::true($answers[3]['result']['isError']);
	Assert::match("Reading '%a%gemini.txt' is not allowed.%a%", $answers[3]['result']['content'][0]['text']);
});


test('the largest allowed file fits into the memory even with the default limit of PHP', function () use ($dir) {
	file_put_contents("$dir/large.pdf", '%PDF-1.4');
	new SplFileObject("$dir/large.pdf", 'r+')->ftruncate(50_000_000);
	[$answers] = runServer(
		['GEMINI_API_KEY' => 'fake-key', 'AI_ACCESS_READ_ROOTS' => $dir],
		[['id' => 3, 'method' => 'tools/call', 'params' => [
			'name' => 'generate_text',
			'arguments' => ['prompt' => 'Hello', 'files' => ["$dir/large.pdf"]],
		]]],
		['-d', 'memory_limit=128M'],
	);
	Assert::match('cURL request failed: %a%', $answers[3]['result']['content'][0]['text'] ?? 'no answer');
	unlink("$dir/large.pdf");
});


test('AI_ACCESS_DENIED takes names of files and paths', function () use ($dir) {
	mkdir("$dir/private");
	file_put_contents("$dir/private/a.txt", 'secret');
	file_put_contents("$dir/b.token", 'secret');
	$call = fn(int $id, string $file) => ['id' => $id, 'method' => 'tools/call', 'params' => [
		'name' => 'generate_text',
		'arguments' => ['prompt' => 'Hello', 'files' => [$file]],
	]];
	[$answers, $errors] = runServer(
		[
			'GEMINI_API_KEY' => 'fake-key',
			'AI_ACCESS_READ_ROOTS' => $dir,
			'AI_ACCESS_DENIED' => implode(PATH_SEPARATOR, ['*.token', "$dir/private", "$dir/missing"]),
		],
		[$call(3, "$dir/private/a.txt"), $call(4, "$dir/b.token")],
	);
	Assert::same("Reading '$dir/private/a.txt' is not allowed. The file may hold a secret.", $answers[3]['result']['content'][0]['text']);
	Assert::same("Reading '$dir/b.token' is not allowed. The file may hold a secret.", $answers[4]['result']['content'][0]['text']);
	Assert::same("[ai-access] WARNING: AI_ACCESS_DENIED names '$dir/missing', which does not exist.\n", $errors);
});

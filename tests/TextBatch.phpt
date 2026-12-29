<?php declare(strict_types=1);

/**
 * Test: the batch of texts, submitted and collected.
 */

use AIAccess\Http;
use AIAccess\Mcp\{ContextCache, CostMeter, Sandbox, TextBatchTools, TextGenerator};
use AIAccess\Provider\{Gemini, OpenAI};
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$dir = getTempDir();
mkdir("$dir/in");
mkdir("$dir/out");
file_put_contents("$dir/in/page.texy", 'page');
file_put_contents("$dir/in/shared.texy", 'shared');


function createBatchGenerator(FakeHttp $http, string $dir): TextGenerator
{
	return new TextGenerator(
		[
			'gemini-' => static fn() => new Gemini\Client('key', $http),
			'gpt-' => static fn() => new OpenAI\Client('key', $http),
		],
		new Sandbox(["$dir/in"], ["$dir/out"]),
		new CostMeter(['gemini-x' => [['input' => 1.0, 'cachedInput' => 0.1, 'output' => 10.0, 'long' => 2000]]]),
		new ContextCache,
		'gpt-x',
		'gemini-x',
	);
}


/**
 * @param  list<mixed[]>  $answers
 */
function geminiJob(string $state, array $answers = [], ?string $createTime = null): Http\Response
{
	return new Http\Response(200, [], [
		'name' => 'batches/one',
		'metadata' => [
			'model' => 'models/gemini-x',
			'state' => "BATCH_STATE_$state",
			'createTime' => $createTime ?? date(DATE_ATOM),
			'batchStats' => ['requestCount' => '2', 'successfulRequestCount' => (string) count($answers)],
		],
	] + ($answers ? ['response' => ['inlinedResponses' => ['inlinedResponses' => $answers]]] : []));
}


/** @return mixed[] */
function batchAnswer(string $path, string $text, string $finish = 'STOP'): array
{
	return ['metadata' => ['key' => $path], 'response' => [
		'candidates' => [['content' => ['parts' => [['text' => $text]], 'role' => 'model'], 'finishReason' => $finish]],
		'usageMetadata' => ['promptTokenCount' => 1100, 'cachedContentTokenCount' => 1000, 'candidatesTokenCount' => 10],
	]];
}


/** @return list<mixed[]> */
function submittedRequests(FakeHttp $http, int $request): array
{
	$payload = json_decode((string) json_encode($http->requests[$request]['payload']), associative: true);
	return $payload['batch']['inputConfig']['requests']['requests'];
}


test('the requests share a cache of the context, the target path is the custom id', function () use ($dir) {
	$http = new FakeHttp([
		new Http\Response(200, [], ['name' => 'cachedContents/c']),
		geminiJob('PENDING'),
	]);
	$result = createBatchGenerator($http, $dir)->submitBatch(
		[
			['outputFile' => "$dir/out/a.txt", 'prompt' => 'Rewrite', 'files' => ["$dir/in/page.texy"]],
			['outputFile' => "$dir/out/b.txt", 'prompt' => 'Shorten'],
		],
		instructions: 'Be brief',
		effort: 'low',
		context: ["$dir/in/shared.texy"],
	);

	Assert::same(
		['id' => 'batches/one+cachedContents/c', 'requestCount' => 2, 'model' => 'gemini-x', 'cache' => ['status' => 'created']],
		$result,
	);
	Assert::same([], glob("$dir/out/*"));
	Assert::same('86400s', $http->requests[0]['payload']['ttl']);

	Assert::contains('models/gemini-x:batchGenerateContent', $http->requests[1]['url']);
	[$a, $b] = submittedRequests($http, 1);
	Assert::same(["$dir/out/a.txt", "$dir/out/b.txt"], [$a['metadata']['key'], $b['metadata']['key']]);
	Assert::same('cachedContents/c', $a['request']['cachedContent']);
	Assert::false(isset($a['request']['systemInstruction']), 'instructions are in the cache');
	Assert::same(
		["<file path=\"$dir/in/page.texy\">\npage\n</file>", 'Rewrite'],
		array_column($a['request']['contents'][0]['parts'], 'text'),
	);
	Assert::same(['Shorten'], array_column($b['request']['contents'][0]['parts'], 'text'));
	Assert::same(65536, $b['request']['generationConfig']['maxOutputTokens']);
});


test('without a cache every request carries the context and the instructions', function () use ($dir) {
	$http = new FakeHttp([
		new Http\Response(400, [], ['error' => ['message' => 'Cached content is too small.']]),
		geminiJob('PENDING'),
	]);
	$result = createBatchGenerator($http, $dir)->submitBatch(
		[['outputFile' => "$dir/out/a.txt", 'prompt' => 'Rewrite']],
		instructions: 'Be brief',
		context: ["$dir/in/shared.texy"],
	);

	Assert::same('batches/one', $result['id']);
	Assert::same('failed', $result['cache']['status'] ?? null);
	[$a] = submittedRequests($http, 1);
	Assert::same('Be brief', $a['request']['systemInstruction']['parts'][0]['text']);
	Assert::same(
		["<file path=\"$dir/in/shared.texy\">\nshared\n</file>", 'Rewrite'],
		array_column($a['request']['contents'][0]['parts'], 'text'),
	);
});


test('a cache of a job that was refused is deleted', function () use ($dir) {
	$http = new FakeHttp([
		new Http\Response(200, [], ['name' => 'cachedContents/c']),
		new Http\Response(400, [], ['error' => ['message' => 'No quota.']]),
		new Http\Response(200, [], []),
	]);
	Assert::exception(
		fn() => createBatchGenerator($http, $dir)->submitBatch(
			[['outputFile' => "$dir/out/a.txt", 'prompt' => 'Rewrite']],
			context: ["$dir/in/shared.texy"],
		),
		AIAccess\ServiceException::class,
		'No quota.',
	);
	Assert::contains('cachedContents/c', $http->requests[2]['url']);
});


test('refused before anything is sent', function () use ($dir) {
	file_put_contents("$dir/out/taken.txt", 'x');
	$cases = [
		[[['outputFile' => "$dir/out/taken.txt", 'prompt' => 'x']], null, 'already exists'],
		[
			[['outputFile' => "$dir/out/twice.txt", 'prompt' => 'x'], ['outputFile' => "$dir/out/twice.txt", 'prompt' => 'y']],
			null,
			'named twice',
		],
		[[['outputFile' => "$dir/out/script.php", 'prompt' => 'x']], null, 'must end with'],
		[[['outputFile' => "$dir/in/a.txt", 'prompt' => 'x']], null, ''],
		[[], null, 'No requests'],
		[[['outputFile' => "$dir/out/a.txt", 'prompt' => 'x']], 'gpt-x', "does not run on 'gpt-x'"],
	];
	foreach ($cases as [$requests, $model, $message]) {
		$http = new FakeHttp([]);
		Assert::exception(
			fn() => createBatchGenerator($http, $dir)->submitBatch($requests, model: $model),
			Throwable::class,
			"%A?%$message%A?%",
		);
		Assert::same([], $http->requests);
	}
	unlink("$dir/out/taken.txt");
});


test('the requests are read from a file and checked', function () use ($dir) {
	$http = new FakeHttp([geminiJob('PENDING')]);
	$tools = new TextBatchTools(createBatchGenerator($http, $dir));
	$requests = [['outputFile' => "$dir/out/a.txt", 'prompt' => 'Rewrite', 'files' => ["$dir/in/page.texy"]]];
	file_put_contents("$dir/in/requests.json", json_encode($requests));
	Assert::same(1, $tools->submitTextBatch(requestsFile: "$dir/in/requests.json")['requestCount']);
	Assert::same("$dir/out/a.txt", submittedRequests($http, 0)[0]['metadata']['key']);

	Assert::exception(
		fn() => $tools->submitTextBatch($requests, "$dir/in/requests.json"),
		InvalidArgumentException::class,
		'Give either requests or requestsFile, not both.',
	);

	foreach (['[{"prompt": "x"}]' => 'does not match the schema: %a%', '[' => 'is not valid JSON: %a%'] as $json => $message) {
		file_put_contents("$dir/in/requests.json", $json);
		Assert::exception(
			fn() => $tools->submitTextBatch(requestsFile: "$dir/in/requests.json"),
			InvalidArgumentException::class,
			"File '%a%requests.json' $message",
		);
	}
});


test('a running batch saves nothing and says to come back later', function () use ($dir) {
	$http = new FakeHttp([geminiJob('RUNNING')]);
	$result = createBatchGenerator($http, $dir)->collectBatch('batches/one+cachedContents/c');

	Assert::same('running', $result['status']);
	Assert::same(['total' => 2, 'completed' => 0, 'failed' => 0], $result['counts']);
	Assert::contains('later', $result['note']);
	Assert::same([], glob("$dir/out/*"));
	Assert::count(1, $http->requests);
});


test('a finished batch saves its answers, prices them, reports the failed ones and deletes the cache', function () use ($dir) {
	$outcomes = static fn() => [
		geminiJob('SUCCEEDED', [
			batchAnswer("$dir/out/a.txt", 'first'),
			batchAnswer("$dir/out/b.txt", 'half', 'MAX_TOKENS'),
			batchAnswer("$dir/out/c.txt", '', 'SAFETY'),
			['metadata' => ['key' => "$dir/out/d.txt"], 'error' => ['message' => 'Internal error']],
		]),
		new Http\Response(200, [], []),
	];
	$http = new FakeHttp($outcomes());
	$result = createBatchGenerator($http, $dir)->collectBatch('batches/one+cachedContents/c');

	Assert::same(['first', 'half'], [file_get_contents("$dir/out/a.txt"), file_get_contents("$dir/out/b.txt")]);
	Assert::same([
		['outputFile' => "$dir/out/a.txt", 'alreadySaved' => false],
		['outputFile' => "$dir/out/b.txt", 'alreadySaved' => false, 'problem' => 'The model did not finish the answer: MAX_TOKENS.'],
	], $result['texts']);
	Assert::same([
		['outputFile' => "$dir/out/c.txt", 'error' => 'No content in the response, finish reason SAFETY.'],
		['outputFile' => "$dir/out/d.txt", 'error' => 'Internal error'],
	], $result['failed']);
	// tokens from the cache cost in full, the rest half: 2000 * 0.1 + (200 * 1 + 20 * 10) / 2;
	// the answers are priced one by one, together they would make a long request
	Assert::same(0.0004, $result['cost']);
	Assert::same(['input' => 200, 'cachedInput' => 2000, 'output' => 20], $result['usage']);
	Assert::contains('cachedContents/c', $http->requests[1]['url']);

	// collecting again saves nothing twice and costs nothing
	$again = createBatchGenerator(new FakeHttp($outcomes()), $dir)->collectBatch('batches/one+cachedContents/c');
	Assert::same([true, true], array_column($again['texts'], 'alreadySaved'));
	Assert::same(0.0, $again['cost']);
	Assert::count(2, glob("$dir/out/*"));

	// a name taken in the meantime by another text gets a number
	file_put_contents("$dir/out/a.txt", 'another');
	$third = createBatchGenerator(new FakeHttp($outcomes()), $dir)->collectBatch('batches/one');
	Assert::same("$dir/out/a-2.txt", $third['texts'][0]['outputFile']);
	Assert::true($third['texts'][0]['renamed'] ?? false);
	Assert::same('first', file_get_contents("$dir/out/a-2.txt"));
	array_map(unlink(...), glob("$dir/out/*"));
});


test('an answer that cannot be saved does not stop the others and is not priced', function () use ($dir) {
	$http = new FakeHttp([geminiJob('SUCCEEDED', [
		batchAnswer("$dir/in/a.txt", 'first'),
		batchAnswer("$dir/out/b.txt", 'second'),
	])]);
	$result = createBatchGenerator($http, $dir)->collectBatch('batches/one');

	Assert::same(
		[['outputFile' => "$dir/in/a.txt", 'error' => "Writing '$dir/in/a.txt' is not allowed. Writable roots: $dir/out."]],
		$result['failed'],
	);
	Assert::same([['outputFile' => "$dir/out/b.txt", 'alreadySaved' => false]], $result['texts']);
	Assert::same('second', file_get_contents("$dir/out/b.txt"));
	Assert::same(0.0002, $result['cost']); // 1000 * 0.1 + (100 * 1 + 10 * 10) / 2
	unlink("$dir/out/b.txt");
});


test('cancelling asks for the job, not for its cache', function () use ($dir) {
	$ok = new Http\Response(200, [], []);
	// a job without answers is asked for once more, then its cache is deleted
	$http = new FakeHttp([geminiJob('RUNNING'), $ok, geminiJob('CANCELLED'), geminiJob('CANCELLED'), $ok]);
	$result = createBatchGenerator($http, $dir)->collectBatch('batches/one+cachedContents/c', cancel: true);
	Assert::contains('batches/one:cancel', $http->requests[1]['url']);
	Assert::same('cancelled', $result['status']);
	Assert::false(isset($result['problem']), 'no problem');
});


test('a batch that has ended is not cancelled, that would destroy its answers, but collected', function () use ($dir) {
	$job = geminiJob('SUCCEEDED', [batchAnswer("$dir/out/a.txt", 'first')]);
	$http = new FakeHttp([$job, $job]);
	$result = createBatchGenerator($http, $dir)->collectBatch('batches/one', cancel: true);

	Assert::notContains('cancel', implode(' ', array_column($http->requests, 'url')));
	Assert::same(["$dir/out/a.txt"], array_column($result['texts'], 'outputFile'));
	unlink("$dir/out/a.txt");
});


test('the list shows the batches of the last days', function () use ($dir) {
	$http = new FakeHttp([new Http\Response(200, [], ['operations' => [
		geminiJob('RUNNING')->getData(),
		geminiJob('SUCCEEDED', createTime: date(DATE_ATOM, time() - 30 * 86400))->getData(),
	]])]);
	$list = createBatchGenerator($http, $dir)->collectBatch()['batches'];
	Assert::same(
		[['batches/one', 'running', ['total' => 2]]],
		array_map(fn($item) => [$item['id'], $item['status'], $item['counts']], $list),
	);
});

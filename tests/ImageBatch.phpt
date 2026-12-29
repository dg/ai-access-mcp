<?php declare(strict_types=1);

/**
 * Test: the batch of images, submitted and collected.
 */

use AIAccess\Http;
use AIAccess\Mcp\{CostMeter, ImageGenerator, Sandbox};
use AIAccess\Provider\OpenAI;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


function createGenerator(Http\Client $http, string $dir): ImageGenerator
{
	return new ImageGenerator(
		static fn() => new OpenAI\Client('key', $http),
		new Sandbox(["$dir/input"], ["$dir/output"]),
		new CostMeter(['gpt-image-2' => [['inputText' => 1.0, 'inputImage' => 2.0, 'outputImage' => 10.0]]]),
		'gpt-image-2',
	);
}


/**
 * @param  mixed[]  $extra
 */
function job(string $id, string $status, array $extra = []): Http\Response
{
	return new Http\Response(
		200,
		[],
		['id' => $id, 'status' => $status, 'endpoint' => '/v1/images/edits', 'created_at' => time()] + $extra,
	);
}


/**
 * @param  list<mixed[]>  $lines
 */
function jsonl(array $lines): Http\Response
{
	return new Http\Response(200, [], implode('', array_map(fn($line) => json_encode($line) . "\n", $lines)));
}


/** @return mixed[] */
function resultLine(string $path, string $image): array
{
	return ['custom_id' => $path, 'response' => ['status_code' => 200, 'body' => [
		'data' => [['b64_json' => base64_encode($image)]],
		'output_format' => 'png',
		'usage' => ['input_tokens' => 30, 'output_tokens' => 20, 'input_tokens_details' => ['text_tokens' => 10, 'image_tokens' => 20]],
	]]];
}


/** @return mixed[] */
function inputLine(string $path, string $prompt): array
{
	return [
		'custom_id' => $path,
		'method' => 'POST',
		'url' => '/v1/images/edits',
		'body' => ['model' => 'gpt-image-2', 'prompt' => $prompt],
	];
}


/**
 * @return list<mixed[]>  the lines of the uploaded input file
 */
function uploadedLines(FakeHttp $http, int $request): array
{
	$lines = explode("\n", trim($http->requests[$request]['payload']['file']));
	return array_map(fn($line) => json_decode($line, associative: true), $lines);
}


$dir = getTempDir();
mkdir("$dir/input");
mkdir("$dir/output");
file_put_contents("$dir/input/ref.png", createPng(4, 4));
file_put_contents("$dir/input/other.png", createPng(2, 2));
$png = createPng(300, 200);


test('the shared settings reach every image, the target path is the custom id', function () use ($dir) {
	$http = new FakeHttp([
		new Http\Response(200, [], ['id' => 'file-1']),
		job('batch_1', 'validating'),
	]);
	$result = createGenerator($http, $dir)->submitBatch(
		[
			['path' => "$dir/output/a.png", 'prompt' => 'a horse'],
			['path' => "$dir/output/b.webp", 'prompt' => 'a cow', 'referenceImages' => ["$dir/input/other.png"], 'quality' => 'low'],
		],
		promptPrefix: "In ink.\n",
		references: ["$dir/input/ref.png"],
		size: '1536x1024',
		quality: 'high',
	);

	Assert::same(['id' => 'batch_1', 'imageCount' => 2, 'model' => 'gpt-image-2'], $result);
	Assert::same([], glob("$dir/output/*"));

	[$a, $b] = uploadedLines($http, 0);
	Assert::same("$dir/output/a.png", $a['custom_id']);
	Assert::same('/v1/images/edits', $a['url']);
	Assert::same("In ink.\n\na horse", $a['body']['prompt']);
	Assert::same(['1536x1024', 'high', 'png'], [$a['body']['size'], $a['body']['quality'], $a['body']['output_format']]);
	Assert::count(1, $a['body']['images']);
	Assert::same(['low', 'webp'], [$b['body']['quality'], $b['body']['output_format']]);
	Assert::notSame($a['body']['images'], $b['body']['images']);

	$payload = $http->requests[1]['payload'];
	Assert::same(['file-1', '/v1/images/edits'], [$payload['input_file_id'], $payload['endpoint']]);
	Assert::same('ai-access-mcp', $payload['metadata']['client']);
	Assert::same("$dir/output: a.png, b.webp", $payload['metadata']['files']);
});


test('images with and without references become two jobs under one id', function () use ($dir) {
	$http = new FakeHttp([
		new Http\Response(200, [], ['id' => 'file-1']),
		job('batch_1', 'validating'),
		new Http\Response(200, [], ['id' => 'file-2']),
		job('batch_2', 'validating'),
	]);
	$result = createGenerator($http, $dir)->submitBatch([
		['path' => "$dir/output/a.png", 'prompt' => 'a'],
		['path' => "$dir/output/b.png", 'prompt' => 'b', 'referenceImages' => ["$dir/input/ref.png"]],
	]);

	Assert::same('batch_1+batch_2', $result['id']);
	Assert::same('/v1/images/generations', $http->requests[1]['payload']['endpoint']);
	Assert::same('/v1/images/edits', $http->requests[3]['payload']['endpoint']);
});


test('refused before anything is sent', function () use ($dir) {
	file_put_contents("$dir/output/taken.txt", 'x');
	$cases = [
		[[['path' => "$dir/output/taken.png", 'prompt' => 'x']], 'already exists'],
		[[['path' => "$dir/output/twice.png", 'prompt' => 'x'], ['path' => "$dir/output/twice.png", 'prompt' => 'y']], 'named twice'],
		[[['path' => "$dir/output/image.gif", 'prompt' => 'x']], 'must end with'],
		[[['path' => "$dir/output/image.jpeg", 'prompt' => 'x', 'background' => 'transparent']], 'JPEG has no transparent background'],
		[[['path' => "$dir/input/image.png", 'prompt' => 'x']], ''],
		[[], 'No images'],
	];
	foreach ($cases as [$images, $message]) {
		$http = new FakeHttp([]);
		Assert::exception(fn() => createGenerator($http, $dir)->submitBatch($images), Throwable::class, "%A?%$message%A?%");
		Assert::same([], $http->requests);
	}
	unlink("$dir/output/taken.txt");
});


test('a running batch saves nothing and says to come back later', function () use ($dir) {
	$http = new FakeHttp([job('batch_1', 'in_progress', ['request_counts' => ['total' => 2, 'completed' => 1, 'failed' => 0]])]);
	$result = createGenerator($http, $dir)->collectBatch('batch_1');

	Assert::same('in_progress', $result['status']);
	Assert::same(['total' => 2, 'completed' => 1, 'failed' => 0], $result['counts']);
	Assert::contains('later', $result['note']);
	Assert::same([], glob("$dir/output/*"));
});


test('a finished batch saves its images with the prompts, at half the price, and reports the failed ones', function () use ($dir, $png) {
	$done = job('batch_1', 'completed', ['input_file_id' => 'in', 'output_file_id' => 'out', 'error_file_id' => 'err']);
	$outcomes = static fn() => [
		$done,
		jsonl([resultLine("$dir/output/a.png", $png)]),
		jsonl([inputLine("$dir/output/a.png", 'a horse'), inputLine("$dir/output/b.png", 'a cow')]),
		jsonl(
			[[
				'custom_id' => "$dir/output/b.png",
				'response' => ['status_code' => 400, 'body' => ['error' => ['message' => 'Rejected by the safety system.']]],
			]],
		),
	];
	$generator = createGenerator($http = new FakeHttp($outcomes()), $dir);
	$result = $generator->collectBatch('batch_1');

	Assert::same($png, file_get_contents("$dir/output/a.png"));
	Assert::same('a horse', file_get_contents("$dir/output/a.txt"));
	Assert::false(file_exists("$dir/output/b.png"));
	Assert::same('completed', $result['status']);
	Assert::same(
		[['path' => "$dir/output/a.png", 'promptFile' => "$dir/output/a.txt", 'alreadySaved' => false, 'cost' => 0.000125]],
		$result['images'],
	);
	Assert::same([['path' => "$dir/output/b.png", 'error' => 'Rejected by the safety system.']], $result['failed']);
	Assert::same(0.000125, $result['cost']);
	Assert::contains('files/out/content', $http->requests[1]['url']);

	$size = getimagesizefromstring((string) $result['preview']) ?: [];
	// the cell takes the 3:2 proportion of the image, with a line for its name below
	Assert::same([256, 185, 'image/webp'], [$size[0] ?? null, $size[1] ?? null, $size['mime'] ?? null]);

	// collecting again saves nothing twice and costs nothing
	$http = new FakeHttp($outcomes());
	$again = createGenerator($http, $dir)->collectBatch('batch_1');
	Assert::same([['path' => "$dir/output/a.png", 'promptFile' => "$dir/output/a.txt", 'alreadySaved' => true]], $again['images']);
	Assert::same(0.0, $again['cost']);
	Assert::same(['a.png', 'a.txt'], array_map(basename(...), glob("$dir/output/*")));

	// a name taken in the meantime by another image gets a number
	file_put_contents("$dir/output/a.png", 'another');
	$third = createGenerator(new FakeHttp($outcomes()), $dir)->collectBatch('batch_1');
	Assert::same("$dir/output/a-2.png", $third['images'][0]['path']);
	Assert::true($third['images'][0]['renamed']);
	Assert::same('a horse', file_get_contents("$dir/output/a-2.txt"));
	array_map(unlink(...), glob("$dir/output/*"));
});


test('an image that cannot be saved does not stop the others', function () use ($dir, $png) {
	$http = new FakeHttp([
		job('batch_1', 'completed', ['output_file_id' => 'out']),
		jsonl([resultLine("$dir/input/a.png", $png), resultLine("$dir/output/b.png", $png)]),
	]);
	$result = createGenerator($http, $dir)->collectBatch('batch_1');

	Assert::same(
		[['path' => "$dir/input/a.png", 'error' => "Writing '$dir/input/a.png' is not allowed. Writable roots: $dir/output."]],
		$result['failed'],
	);
	Assert::same(["$dir/output/b.png"], array_column($result['images'], 'path'));
	Assert::same($png, file_get_contents("$dir/output/b.png"));
	array_map(unlink(...), glob("$dir/output/*"));
});


test('the contact sheet of a large batch stays small, in size and in memory', function () use ($dir) {
	$large = createPng(1536, 1024);
	$paths = array_map(fn($i) => "$dir/output/$i.png", range(1, 42));
	$http = new FakeHttp([
		job('batch_1', 'completed', ['output_file_id' => 'out']),
		jsonl(array_map(fn($path) => resultLine($path, $large), $paths)),
	]);
	memory_reset_peak_usage();
	$before = memory_get_usage();
	$result = createGenerator($http, $dir)->collectBatch('batch_1');

	Assert::count(42, $result['images']);
	Assert::same('The contact sheet shows only the first 40 images.', $result['note']);
	$size = getimagesizefromstring((string) $result['preview']) ?: [];
	Assert::same([1024, 1850], [$size[0] ?? null, $size[1] ?? null]); // 4 columns and 10 rows
	Assert::true(memory_get_peak_usage() - $before < 40_000_000); // one image takes 6 MB, the sheet 8 MB
	array_map(unlink(...), glob("$dir/output/*"));
});


test('a job refused as a whole says why', function () use ($dir) {
	$http = new FakeHttp([job('batch_1', 'failed', ['errors' => ['data' => [['message' => 'custom_id is too long.']]]])]);
	$result = createGenerator($http, $dir)->collectBatch('batch_1');

	Assert::same('failed', $result['status']);
	Assert::same('Batch errors: custom_id is too long.', $result['error']);
	Assert::same([], $result['images']);
});


test('the list shows only the batches of this server', function () use ($dir) {
	$http = new FakeHttp([new Http\Response(200, [], ['data' => [
		[
			'id' => 'batch_1',
			'status' => 'completed',
			'created_at' => time(),
			'metadata' => ['client' => 'ai-access-mcp', 'files' => 'W:/x: a.png'],
		],
		['id' => 'batch_2', 'status' => 'completed', 'created_at' => time(), 'metadata' => null],
		['id' => 'batch_3', 'status' => 'completed', 'created_at' => time() - 30 * 86400, 'metadata' => ['client' => 'ai-access-mcp']],
	]])]);
	$list = createGenerator($http, $dir)->collectBatch()['batches'];

	Assert::same(['batch_1'], array_column($list, 'id'));
	Assert::same('W:/x: a.png', $list[0]['files']);
});


test('cancelling asks for every part', function () use ($dir) {
	$http = new FakeHttp([
		job('batch_1', 'in_progress'),
		job('batch_1', 'cancelling'),
		job('batch_2', 'in_progress'),
		job('batch_2', 'cancelling'),
		job('batch_1', 'cancelling'),
		job('batch_2', 'cancelling'),
	]);
	$result = createGenerator($http, $dir)->collectBatch('batch_1+batch_2', cancel: true);

	Assert::contains('batches/batch_1/cancel', $http->requests[1]['url']);
	Assert::contains('batches/batch_2/cancel', $http->requests[3]['url']);
	Assert::same('cancelling', $result['status']);
	Assert::false(isset($result['problem']), 'no problem');
});


test('a part that cannot be cancelled does not prevent the others from it', function () use ($dir) {
	$http = new FakeHttp([
		job('batch_1', 'in_progress'),
		new Http\Response(409, [], ['error' => ['message' => 'It is completed.']]),
		job('batch_2', 'in_progress'),
		job('batch_2', 'cancelling'),
		job('batch_1', 'completed'),
		job('batch_2', 'cancelling'),
	]);
	$result = createGenerator($http, $dir)->collectBatch('batch_1+batch_2', cancel: true);

	Assert::contains('batches/batch_2/cancel', $http->requests[3]['url']);
	Assert::same('completed+cancelling', $result['status']);
	Assert::same('Job batch_1 was not cancelled: It is completed.', $result['problem']);
});

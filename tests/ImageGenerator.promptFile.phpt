<?php declare(strict_types=1);

/**
 * Test: a prompt that cannot be written beside a paid image.
 */

namespace AIAccess\Mcp;

use AIAccess\Http;
use AIAccess\Provider\OpenAI;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


/**
 * Stands in for the global function, so the attempts to rename a file do not take seconds.
 */
function usleep(int $microseconds): void
{
}


$dir = getTempDir();
$http = new readonly class ("$dir/horse.txt") implements Http\Client {
	public function __construct(
		private string $file,
	) {
	}


	public function fetch(
		string $url,
		string|array|Http\FormData|null $payload = null,
		array $headers = [],
		?string $method = null,
		?\Closure $onChunk = null,
	): Http\Response
	{
		unlink($this->file);
		mkdir($this->file); // a directory cannot be replaced by a file
		return new Http\Response(200, [], ['data' => [['b64_json' => base64_encode('image')]]]);
	}
};


test('the image stays and the result says what is missing', function () use ($dir, $http) {
	$generator = new ImageGenerator(
		static fn() => new OpenAI\Client('key', $http),
		new Sandbox([], [$dir]),
		new CostMeter([]),
		'gpt-image-x',
	);
	$result = $generator->generate('a horse', "$dir/horse.png");

	Assert::same("$dir/horse.png", $result['path']);
	Assert::same('image', file_get_contents("$dir/horse.png"));
	Assert::match("Cannot write file '$dir/horse.txt', the content is kept in '$dir/horse.txt.%h%.tmp'.", $result['problem'] ?? '');
});

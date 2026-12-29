<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use AIAccess\Chat\{Effort, FinishReason, Response, Role, Usage};
use AIAccess\Media;
use AIAccess\Provider\{Gemini, OpenAI};
use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Validator;
use function count, is_array, is_scalar, is_string, strlen;


/**
 * Asks another model for a text, with files read by the server and a shared context in a cache.
 */
final class TextGenerator
{
	/** one request of a batch */
	public const RequestSchema = [
		'type' => 'object',
		'properties' => [
			'outputFile' => ['type' => 'string', 'description' => 'Absolute path of a new file for the answer'],
			'prompt' => ['type' => 'string'],
			'files' => [
				'type' => 'array',
				'items' => ['type' => 'string'],
				'description' => 'Absolute paths of texts, images or PDFs for this request',
			],
		],
		'required' => ['outputFile', 'prompt'],
		'additionalProperties' => false,
	];

	private const MaxConversations = 16;

	private const DefaultMaxOutputTokens = 65536;

	private const OutputExtensions = ['txt', 'md', 'texy', 'json', 'neon', 'csv', 'xml', 'yaml', 'yml', 'html'];

	/** a batch runs on Gemini alone, whose jobs carry the usage of every answer and may share a cache */
	private const BatchPrefix = 'gemini-';

	/** the Batch API charges half of the live price */
	private const BatchShare = 0.5;

	/** days */
	private const ListedDays = 7;

	/** @var array<string, array{chat: Gemini\Chat|OpenAI\Chat, model: string, schema: ?mixed[], cached: ?array{instructions: string, context: string}}> */
	private array $conversations = [];


	public function __construct(
		/** @var array<string, \Closure(): (Gemini\Client|OpenAI\Client)> prefix of the model id => client */
		private readonly array $providers,
		private readonly Sandbox $sandbox,
		private readonly CostMeter $meter,
		private readonly ContextCache $cache,
		private readonly string $defaultModel,
		private readonly string $defaultBatchModel,
	) {
	}


	/**
	 * @param  list<string>  $files
	 * @param  list<string>  $context
	 * @param  ?mixed[]  $responseSchema
	 * @return array<string, mixed>
	 */
	public function generate(
		string $prompt,
		?string $instructions = null,
		?string $model = null,
		?string $effort = null,
		?int $maxOutputTokens = null,
		array $files = [],
		array $context = [],
		?array $responseSchema = null,
		?string $outputFile = null,
		?string $conversation = null,
	): array
	{
		if (
			$conversation !== null
			&& ($instructions !== null || $model !== null || $effort !== null || $context || $responseSchema !== null)
		) {
			throw new \InvalidArgumentException('A conversation keeps its instructions, model, effort, context and schema, omit them when continuing it.');
		}

		$outputPath = $outputFile === null ? null : $this->resolveOutput($outputFile);
		$parts = $this->buildParts($files);
		$state = $conversation === null
			? null
			: $this->conversations[$conversation] ?? throw new \InvalidArgumentException("Unknown conversation '$conversation', the server may have been restarted. Start a new one.");

		$reserved = $outputPath === null ? null : ReservedFile::reserve($outputPath);
		try {
			if ($state === null) {
				['state' => $state, 'prefix' => $prefix, 'cacheInfo' => $cacheInfo]
					= $this->start($instructions, $model, $effort, $context, $responseSchema);
				if ($prefix !== '') {
					array_unshift($parts, $prefix);
				}
			} else {
				$cacheInfo = $this->renewCache($state);
			}

			$state['chat']->setOptions(maxOutputTokens: $maxOutputTokens ?? self::DefaultMaxOutputTokens);
			$response = $state['chat']->sendMessage([...$parts, $prompt]);
		} catch (\Throwable $e) {
			$reserved?->release();
			throw $e;
		}

		$id = $conversation ?? bin2hex(random_bytes(6));
		$this->remember($id, $state);
		return $this->describe($response, $id, $state, $cacheInfo, $reserved);
	}


	/**
	 * Submits the requests as one batch job, which costs half and finishes within 24 hours. Everything
	 * is checked before anything is sent; no file is created until the answers are collected. The target
	 * path travels as the custom id of its request and the cache in the id of the batch, so the server
	 * keeps no state.
	 * @param  list<array{outputFile: string, prompt: string, files?: list<string>}>  $requests
	 * @param  list<string>  $context
	 * @param  ?mixed[]  $responseSchema
	 * @return array{id: string, requestCount: int, model: string, cache?: array{status: string, error?: string}}
	 */
	public function submitBatch(
		array $requests,
		?string $instructions = null,
		?string $model = null,
		?string $effort = null,
		?int $maxOutputTokens = null,
		array $context = [],
		?array $responseSchema = null,
	): array
	{
		$model ??= $this->defaultBatchModel;
		$client = $this->createBatchClient($model);
		if (!$requests) {
			throw new \InvalidArgumentException('No requests given.');
		}

		$messages = [];
		foreach ($requests as $request) {
			$target = $this->resolveOutput($request['outputFile']);
			if (file_exists($target) || isset($messages[$target])) {
				throw new \InvalidArgumentException("File '$target' already exists or is named twice, choose another name.");
			}
			$messages[$target] = [...$this->buildParts($request['files'] ?? []), $request['prompt']];
		}

		$contextText = $this->readContext($context);
		$cacheInfo = $contextText === ''
			? ['name' => null]
			: $this->cache->createForBatch($client, $model, $instructions ?? '', $contextText);
		$cacheName = $cacheInfo['name'];
		unset($cacheInfo['name']);

		try {
			$batch = $client->createBatch();
			foreach ($messages as $target => $parts) {
				$chat = $batch->addChat($target, $model);
				$prefix = $this->configure($chat, $instructions, $effort, $responseSchema, $contextText, $cacheName);
				$chat->setOptions(maxOutputTokens: $maxOutputTokens ?? self::DefaultMaxOutputTokens);
				$chat->addMessage($prefix === '' ? $parts : [$prefix, ...$parts], Role::User);
			}
			$id = $batch->submit()->getId();
		} catch (\Throwable $e) {
			if ($cacheName !== null) {
				ContextCache::discard($client, $cacheName);
			}
			throw $e;
		}

		return [
			'id' => $cacheName === null ? $id : "$id+$cacheName",
			'requestCount' => count($messages),
			'model' => $model,
		] + ($cacheInfo ? ['cache' => $cacheInfo] : []);
	}


	/**
	 * Reads the requests of a batch from a JSON file.
	 * @return list<array{outputFile: string, prompt: string, files?: list<string>}>
	 */
	public function readRequests(string $file): array
	{
		$json = Media::fromFile($this->sandbox->resolveReadable($file))->getData();
		$problem = self::findSchemaProblem($json, ['type' => 'array', 'items' => self::RequestSchema], "File '$file'");
		return $problem === null
			? json_decode($json, associative: true)
			: throw new \InvalidArgumentException($problem);
	}


	/**
	 * Reports the state of a batch submitted by submitBatch(), waiting for it up to $wait seconds,
	 * and once it has ended saves its answers. Collecting again saves nothing twice. Without an id,
	 * lists the batches of the last days.
	 * @return array<string, mixed>
	 */
	public function collectBatch(?string $id = null, int $wait = 0, bool $cancel = false): array
	{
		$client = $this->createBatchClient(self::BatchPrefix);
		if ($id === null) {
			return ['batches' => self::listBatches($client)];
		}

		$parts = explode('+', $id, 2);
		$jobId = $parts[0];
		$cacheName = $parts[1] ?? null;
		$problem = $cancel ? BatchWaiter::cancel($client, [$jobId]) : null;
		$jobs = BatchWaiter::waitFor($client->retrieveBatch(...), [$jobId], $wait);
		$job = $jobs[0];
		$state = ['id' => $id] + self::describeJob($job);
		if ($error = $job->getError()) {
			$state['error'] = $error;
		}
		if ($problem !== null) {
			$state['problem'] = $problem;
		}
		if (BatchWaiter::isRunning($jobs)) {
			return $state + ['note' => BatchWaiter::NotFinished];
		}

		$answers = self::readAnswers($job);
		$saved = $failed = $costs = [];
		$tokens = ['input' => 0, 'cachedInput' => 0, 'output' => 0];
		$model = preg_replace('~^models/~', '', (string) ($job->getRawResponse()['metadata']['model'] ?? $this->defaultBatchModel));
		foreach ($job->getResults() as $path => $result) {
			$answer = $answers[$path] ?? null;
			if ($answer === null || $answer->getText() === '') {
				$failed[] = ['outputFile' => $path, 'error' => $result->error ?? 'The answer is empty.'];
				continue;
			}

			try {
				$item = $this->saveAnswer($path, $answer->getText());
			} catch (\InvalidArgumentException|\RuntimeException $e) {
				$failed[] = ['outputFile' => $path, 'error' => $e->getMessage()];
				continue;
			}
			if (!$item['alreadySaved']) {
				$used = self::priceTokens($answer->getUsage(), $model);
				$costs[] = $this->meter->record($model, $used, self::BatchShare)['cost'];
				foreach ($tokens as $kind => $count) {
					$tokens[$kind] = $count + ($used[$kind] ?? 0);
				}
			}
			$problem = self::findFinishProblem($answer);
			$saved[] = $item + ($problem === null ? [] : ['problem' => $problem]);
		}

		if ($cacheName !== null) {
			ContextCache::discard($client, $cacheName);
		}

		return $state + [
			'texts' => $saved,
			'failed' => $failed,
			'usage' => $tokens,
			// unknown when the price of any answer is
			'cost' => in_array(null, $costs, true) ? null : round(array_sum($costs), 6),
			'sessionCost' => $this->meter->getTotal(),
		];
	}


	private function resolveOutput(string $path): string
	{
		if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::OutputExtensions, true)) {
			throw new \InvalidArgumentException("Path '$path' must end with one of: " . implode(', ', self::OutputExtensions) . '.');
		}
		return $this->sandbox->resolveWritable($path);
	}


	/**
	 * Files in the given order: a text under a tag naming its path, anything else as a media part.
	 * @param  list<string>  $files
	 * @return list<string|Media>
	 */
	private function buildParts(array $files): array
	{
		$parts = [];
		foreach ($files as $file) {
			$media = Media::fromFile($this->sandbox->resolveReadable($file));
			if (self::isText($media->getData())) {
				$parts[] = self::tagFile($file, $media->getData());
			} elseif ($media->isImage() || $media->getMimeType() === 'application/pdf') {
				$parts[] = "<file path=\"$file\">attached below</file>";
				$parts[] = $media;
			} else {
				throw new \InvalidArgumentException("File '$file' is neither a text, an image nor a PDF.");
			}
		}
		return $parts;
	}


	/**
	 * @param  list<string>  $context
	 * @param  ?mixed[]  $schema
	 * @return array{state: array{chat: Gemini\Chat|OpenAI\Chat, model: string, schema: ?mixed[], cached: ?array{instructions: string, context: string}}, prefix: string, cacheInfo: ?array{name: ?string, status: string, error?: string}}
	 */
	private function start(?string $instructions, ?string $model, ?string $effort, array $context, ?array $schema): array
	{
		$model ??= $this->defaultModel;
		$client = $this->createClient($model);
		$chat = $client->createChat($model);
		$contextText = $this->readContext($context);

		$cacheInfo = $contextText !== '' && $client instanceof Gemini\Client
			? $this->cache->obtain($client, $model, $instructions ?? '', $contextText)
			: null;

		$cacheName = $cacheInfo['name'] ?? null;
		return [
			'state' => [
				'chat' => $chat,
				'model' => $model,
				'schema' => $schema,
				'cached' => $cacheName === null ? null : ['instructions' => $instructions ?? '', 'context' => $contextText],
			],
			'prefix' => $this->configure($chat, $instructions, $effort, $schema, $contextText, $cacheName),
			'cacheInfo' => $cacheInfo,
		];
	}


	/**
	 * Gives a conversation its cache back when another context has replaced it or when it has expired.
	 * @param  array{chat: Gemini\Chat|OpenAI\Chat, model: string, schema: ?mixed[], cached: ?array{instructions: string, context: string}}  $state
	 * @return ?array{name: ?string, status: string, error?: string}  null when the conversation has no cache
	 */
	private function renewCache(array $state): ?array
	{
		$client = $this->createClient($state['model']);
		if ($state['cached'] === null || !$client instanceof Gemini\Client || !$state['chat'] instanceof Gemini\Chat) {
			return null;
		}

		$cacheInfo = $this->cache->obtain($client, $state['model'], $state['cached']['instructions'], $state['cached']['context']);
		if ($cacheInfo['name'] === null) {
			throw new \RuntimeException('The context of the conversation could not be cached again: ' . ($cacheInfo['error'] ?? 'unknown error'));
		}
		$state['chat']->setCachedContent($cacheInfo['name']);
		return $cacheInfo;
	}


	/**
	 * Sets the chat up and returns the context its first message has to carry, none when it is in the cache.
	 * @param  ?mixed[]  $schema
	 */
	private function configure(
		Gemini\Chat|OpenAI\Chat $chat,
		?string $instructions,
		?string $effort,
		?array $schema,
		string $contextText,
		?string $cacheName,
	): string
	{
		if ($effort !== null) {
			$chat->setEffort(Effort::from($effort));
		}
		if ($schema !== null) {
			$chat->setResponseSchema(self::restoreObjects($schema));
		}

		if ($cacheName !== null && $chat instanceof Gemini\Chat) { // the API refuses instructions beside a cache, they are stored in it
			$chat->setCachedContent($cacheName);
			return '';
		} elseif ($instructions !== null) {
			$chat->setSystemInstruction($instructions);
		}
		return $contextText;
	}


	private function createClient(string $model): Gemini\Client|OpenAI\Client
	{
		foreach ($this->providers as $prefix => $factory) {
			if (str_starts_with($model, $prefix)) {
				return $factory();
			}
		}
		throw new \InvalidArgumentException("Model '$model' is not available, available: " . implode('*, ', array_keys($this->providers)) . '*.');
	}


	private function createBatchClient(string $model): Gemini\Client
	{
		$client = $this->createClient($model);
		return $client instanceof Gemini\Client
			? $client
			: throw new \InvalidArgumentException("A batch of texts does not run on '$model', available: " . self::BatchPrefix . '*.');
	}


	/**
	 * @param  list<string>  $files
	 */
	private function readContext(array $files): string
	{
		return implode("\n", array_map($this->readContextFile(...), $files));
	}


	private function readContextFile(string $file): string
	{
		$data = Media::fromFile($this->sandbox->resolveReadable($file))->getData();
		return self::isText($data)
			? self::tagFile($file, $data)
			: throw new \InvalidArgumentException("Context file '$file' must be a text.");
	}


	/**
	 * @param  array{chat: Gemini\Chat|OpenAI\Chat, model: string, schema: ?mixed[], cached: ?array{instructions: string, context: string}}  $state
	 */
	private function remember(string $id, array $state): void
	{
		unset($this->conversations[$id]);
		$this->conversations[$id] = $state;
		if (count($this->conversations) > self::MaxConversations) {
			array_shift($this->conversations);
		}
	}


	/**
	 * @param  array{chat: Gemini\Chat|OpenAI\Chat, model: string, schema: ?mixed[], cached: ?array{instructions: string, context: string}}  $state
	 * @param  ?array{name: ?string, status: string, error?: string}  $cacheInfo
	 * @return array<string, mixed>
	 */
	private function describe(Response $response, string $id, array $state, ?array $cacheInfo, ?ReservedFile $output): array
	{
		$text = $response->getText();
		$usage = $response->getUsage();
		$model = $state['model'];
		$problems = [self::findFinishProblem($response)];

		$result = ['model' => $model, 'conversation' => $id, 'finishReason' => $response->getRawFinishReason()];
		if ($output === null) {
			$result['text'] = $text;
		} else {
			try {
				$output->write($text);
				$result += ['outputFile' => $output->path, 'bytes' => strlen($text)];
			} catch (\RuntimeException $e) {
				$output->release();
				$result['text'] = $text;
				$problems[] = $e->getMessage();
			}
		}

		if ($cacheInfo !== null) {
			$result['cache'] = $this->describeCache($model, $cacheInfo, $usage);
		}
		// a schema that refers to itself exhausts the memory, so the paid answer must be in its file by now
		$problems[] = self::findSchemaProblem($text, $state['schema']);
		if ($problems = array_filter($problems)) {
			$result['problem'] = implode(' ', $problems);
		}

		return $result
			+ ['usage' => [
				'inputTokens' => $usage?->inputTokens,
				'cacheReadTokens' => $usage?->cacheReadTokens,
				'outputTokens' => $usage?->outputTokens,
				'reasoningTokens' => $usage?->reasoningTokens,
			]]
			+ $this->meter->record($model, self::priceTokens($usage, $model));
	}


	/**
	 * @param  array{status: string, error?: string, name?: ?string}  $info
	 * @return array<string, mixed>
	 */
	private function describeCache(string $model, array $info, ?Usage $usage): array
	{
		unset($info['name']);
		$read = (int) $usage?->cacheReadTokens;
		return $info + ['readTokens' => $read, 'storageCostPerHour' => $this->meter->estimate($model, ['cacheStorageHour' => $read])];
	}


	/**
	 * Saves the answer under its name, or under a numbered one when somebody took the name since;
	 * a paid answer is never lost. An identical text already there means it was collected before.
	 * @return array{outputFile: string, alreadySaved: bool, renamed?: bool}
	 */
	private function saveAnswer(string $target, string $text): array
	{
		$target = $this->resolveOutput($target);
		$extension = pathinfo($target, PATHINFO_EXTENSION);
		$base = substr($target, 0, -strlen($extension) - 1);
		for ($n = 1;; $n++) {
			$path = $n === 1 ? $target : "$base-$n.$extension";
			if (@file_get_contents($path) === $text) { // @ a missing file is just not the same
				return ['outputFile' => $path, 'alreadySaved' => true];
			}

			try {
				$file = ReservedFile::reserve($path);
			} catch (\InvalidArgumentException) {
				continue;
			}
			try {
				$file->write($text);
			} catch (\Throwable $e) {
				$file->release();
				throw $e;
			}
			return ['outputFile' => $path, 'alreadySaved' => false] + ($n > 1 ? ['renamed' => true] : []);
		}
	}


	/**
	 * @return list<array<string, mixed>>
	 */
	private static function listBatches(Gemini\Client $client): array
	{
		$list = [];
		$since = time() - self::ListedDays * 86400;
		foreach ($client->listBatches() as $job) {
			$created = $job->getCreatedAt();
			if ($created !== null && $created->getTimestamp() >= $since) {
				['status' => $status, 'counts' => $counts] = self::describeJob($job);
				$list[] = [
					'id' => $job->getId(),
					'status' => $status,
					'counts' => ['total' => $counts['total']], // a listed job has all its requests pending even when it has ended
					'createdAt' => $created->format(DATE_ATOM),
				];
			}
		}
		return $list;
	}


	/**
	 * @return array{status: string, counts: array{total: int, completed: int, failed: int}}
	 */
	private static function describeJob(Gemini\BatchResponse $job): array
	{
		$data = $job->getRawResponse()['metadata'] ?? [];
		$stats = $data['batchStats'] ?? [];
		return [
			'status' => strtolower(str_replace('BATCH_STATE_', '', (string) ($data['state'] ?? '?'))),
			'counts' => [
				'total' => (int) ($stats['requestCount'] ?? 0),
				'completed' => (int) ($stats['successfulRequestCount'] ?? 0),
				'failed' => (int) ($stats['failedRequestCount'] ?? 0),
			],
		];
	}


	/**
	 * The answers of a finished job with their usage and finish reason, which its results do not carry.
	 * @return array<string, Gemini\ChatResponse>  keyed by the target path
	 */
	private static function readAnswers(Gemini\BatchResponse $job): array
	{
		$answers = [];
		foreach ($job->getRawResponse()['response']['inlinedResponses']['inlinedResponses'] ?? [] as $item) {
			if (is_string($item['metadata']['key'] ?? null) && is_array($item['response'] ?? null)) {
				$answers[$item['metadata']['key']] = new Gemini\ChatResponse($item['response']);
			}
		}
		return $answers;
	}


	/**
	 * Both providers count the tokens read from a cache and written to it into the input; only Gemini leaves
	 * the reasoning out of the output.
	 * @return ?array<string, int>
	 */
	private static function priceTokens(?Usage $usage, string $model): ?array
	{
		return $usage === null
			? null
			: [
				'input' => max(0, (int) $usage->inputTokens - (int) $usage->cacheReadTokens - (int) $usage->cacheWriteTokens),
				'cachedInput' => (int) $usage->cacheReadTokens,
				'cacheWrite' => (int) $usage->cacheWriteTokens,
				'output' => (int) $usage->outputTokens + (str_starts_with($model, 'gemini-') ? (int) $usage->reasoningTokens : 0),
			];
	}


	private static function findFinishProblem(Response $response): ?string
	{
		return $response->getFinishReason() === FinishReason::Complete
			? null
			: 'The model did not finish the answer: ' . self::stringify($response->getRawFinishReason()) . '.';
	}


	/**
	 * @param  ?mixed[]  $schema
	 */
	private static function findSchemaProblem(string $text, ?array $schema, string $subject = 'The answer'): ?string
	{
		if ($schema === null) {
			return null;
		}

		$data = json_decode($text);
		if (json_last_error() !== JSON_ERROR_NONE) {
			return "$subject is not valid JSON: " . json_last_error_msg() . '.';
		}

		try {
			$error = (new Validator)->validate($data, (object) json_decode((string) json_encode(self::restoreObjects($schema))))->error();
		} catch (SchemaException $e) {
			return 'The schema could not be checked: ' . $e->getMessage();
		}
		return $error === null ? null : "$subject does not match the schema: " . $error->message();
	}


	/**
	 * Turns the empty arrays of a schema back into objects where `{}` belongs; the SDK decodes both to an array.
	 * @param  mixed[]  $schema
	 * @return mixed[]
	 */
	private static function restoreObjects(array $schema): array
	{
		$restore = static fn(mixed $value) => is_array($value) ? (self::restoreObjects($value) ?: new \stdClass) : $value;
		foreach ($schema as $keyword => $value) {
			$schema[$keyword] = match ($keyword) {
				'properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'
					=> array_map($restore, (array) $value) ?: new \stdClass,
				'allOf', 'anyOf', 'oneOf', 'prefixItems' => array_map($restore, (array) $value),
				'items', 'additionalProperties', 'contains', 'propertyNames', 'unevaluatedItems', 'unevaluatedProperties',
				'not', 'if', 'then', 'else' => $restore($value),
				default => $value,
			};
		}
		return $schema;
	}


	private static function stringify(mixed $value): string
	{
		return is_scalar($value) ? (string) $value : (string) json_encode($value);
	}


	private static function tagFile(string $file, string $content): string
	{
		return "<file path=\"$file\">\n$content\n</file>";
	}


	private static function isText(string $data): bool
	{
		return !str_contains($data, "\0") && preg_match('//u', $data) === 1;
	}
}

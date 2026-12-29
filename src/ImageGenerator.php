<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use AIAccess\Media;
use AIAccess\Provider\OpenAI;
use function count, function_exists, is_array, is_string, strlen;


/**
 * Generates images into files named by the caller, with the prompt in a text file beside each,
 * one at a time or as a batch job of the provider.
 */
final readonly class ImageGenerator
{
	private const Formats = ['png' => 'png', 'jpg' => 'jpeg', 'jpeg' => 'jpeg', 'webp' => 'webp'];

	private const ModelPrefix = 'gpt-image-';

	private const PreviewSize = 512;

	/** marks the batch jobs of this server among all jobs of the account */
	private const BatchTag = 'ai-access-mcp';

	/** the Batch API charges half of the live price */
	private const BatchShare = 0.5;

	/** days */
	private const ListedDays = 7;

	private const SheetColumns = 4;

	private const SheetCell = 256;

	/** pixels, a picture with a longer side may be refused by the assistant */
	private const SheetMaxHeight = 2000;


	public function __construct(
		/** @var \Closure(): OpenAI\Client */
		private \Closure $clientFactory,
		private Sandbox $sandbox,
		private CostMeter $meter,
		private string $defaultModel,
	) {
	}


	/**
	 * @param  list<string>  $references
	 * @return array{path: string, promptFile: string, model: string, size: ?string, quality: ?string, background: ?string, referenceCount: int, usage: ?array<string, int>, cost: ?float, sessionCost: float, preview: ?string, problem?: string}
	 */
	public function generate(
		string $prompt,
		string $path,
		array $references = [],
		?string $size = null,
		?string $quality = null,
		?string $background = null,
		?string $model = null,
	): array
	{
		$model = $this->checkModel($model);
		[$target, $promptTarget, $format] = $this->resolveOutput($path, $background);
		$media = array_map(fn(string $reference) => Media::fromFile($this->sandbox->resolveReadable($reference)), $references);

		$reserved = [];
		try {
			$reserved[] = $imageFile = ReservedFile::reserve($target);
			$reserved[] = $promptFile = ReservedFile::reserve($promptTarget);
			$image = ($this->clientFactory)()->generateImage($prompt, $model, $media, $size, $quality, $background, $format);
			$response = $image->getRawResponse() ?? [];
			$tokens = self::extractTokens($response['usage'] ?? null);
			$cost = $this->meter->record($model, $tokens);
			$imageFile->write($image->getData());
		} catch (\Throwable $e) {
			foreach ($reserved as $file) {
				$file->release();
			}
			throw $e;
		}

		$problem = self::writePrompt($promptFile, $prompt);
		return [
			'path' => $target,
			'promptFile' => $promptTarget,
			'model' => $model,
			'size' => $response['size'] ?? $size,
			'quality' => $response['quality'] ?? $quality,
			'background' => $response['background'] ?? $background,
			'referenceCount' => count($references),
			'usage' => $tokens,
			...$cost,
			'preview' => self::createPreview($image->getData()),
		] + ($problem === null ? [] : ['problem' => $problem]);
	}


	/**
	 * Submits the images as a batch job, which costs half and finishes within 24 hours. Everything
	 * is checked before anything is sent; no file is created until the results are collected.
	 * The target path travels as the custom id of its request, so the server keeps no state.
	 * @param  list<array{path: string, prompt: string, referenceImages?: list<string>, size?: ?string, quality?: ?string, background?: ?string}>  $images
	 * @param  list<string>  $references  for the images that name none of their own
	 * @return array{id: string, imageCount: int, model: string}
	 */
	public function submitBatch(
		array $images,
		string $promptPrefix = '',
		array $references = [],
		?string $size = null,
		?string $quality = null,
		?string $background = null,
		?string $model = null,
	): array
	{
		$model = $this->checkModel($model);
		if (!$images) {
			throw new \InvalidArgumentException('No images given.');
		}

		$client = ($this->clientFactory)();
		$batches = $files = $media = [];
		foreach ($images as $image) {
			$imageBackground = $image['background'] ?? $background;
			[$target, $promptTarget, $format] = $this->resolveOutput($image['path'], $imageBackground);
			foreach ([$target, $promptTarget] as $file) {
				if (file_exists($file) || isset($files[$file])) {
					throw new \InvalidArgumentException("File '$file' already exists or is named twice, choose another name.");
				}
				$files[$file] = true;
			}

			$imageReferences = $image['referenceImages'] ?? $references;
			// generating and editing are different endpoints, and one job takes only one
			$kind = $imageReferences ? 'edits' : 'generations';
			$batches[$kind] ??= ['batch' => $client->createBatch(), 'paths' => []];
			$batches[$kind]['paths'][] = $target;
			$prompt = $promptPrefix === '' ? $image['prompt'] : rtrim($promptPrefix) . "\n\n" . $image['prompt'];
			$request = $batches[$kind]['batch']->addImageRequest($target, $prompt, $model)->setOptions(
				size: $image['size'] ?? $size,
				quality: $image['quality'] ?? $quality,
				background: $imageBackground,
				format: $format,
			);
			foreach ($imageReferences as $reference) {
				$request->addReference($media[$reference] ??= Media::fromFile($this->sandbox->resolveReadable($reference)));
			}
		}

		$ids = [];
		foreach ($batches as ['batch' => $batch, 'paths' => $paths]) {
			try {
				$ids[] = $batch->setMetadata(['client' => self::BatchTag, 'files' => self::summarize($paths)])->submit()->getId();
			} catch (\Throwable $e) {
				throw $ids
					? new \RuntimeException("Job {$ids[0]} was submitted and runs on, the rest failed: {$e->getMessage()}", previous: $e)
					: $e;
			}
		}

		return ['id' => implode('+', $ids), 'imageCount' => count($images), 'model' => $model];
	}


	/**
	 * Reports the state of a batch submitted by submitBatch(), waiting for it up to $wait seconds,
	 * and once it has ended saves its images. Collecting again saves nothing twice. Without an id,
	 * lists the batches of the last days.
	 * @return array<string, mixed>
	 */
	public function collectBatch(?string $id = null, int $wait = 0, bool $cancel = false): array
	{
		$client = ($this->clientFactory)();
		if ($id === null) {
			return ['batches' => $this->listBatches($client)];
		}

		$ids = explode('+', $id);
		$problem = $cancel ? BatchWaiter::cancel($client, $ids) : null;
		$jobs = BatchWaiter::waitFor($client->retrieveBatch(...), $ids, $wait);
		$state = [
			'id' => $id,
			'status' => implode('+', array_unique(array_map(fn($job) => $job->getRawResponse()['status'] ?? '?', $jobs))),
			'counts' => self::countRequests($jobs),
		];
		// a job refused as a whole, such as by validation, has no results that would tell
		if ($errors = array_filter(array_map(fn($job) => $job->getError(), $jobs))) {
			$state['error'] = implode(' ', $errors);
		}
		if ($problem !== null) {
			$state['problem'] = $problem;
		}
		if (BatchWaiter::isRunning($jobs)) {
			return $state + ['note' => BatchWaiter::NotFinished];
		}

		$saved = $failed = $costs = [];
		foreach ($jobs as $job) {
			$requests = null;
			foreach ($job->getResults() as $path => $result) {
				$image = $result->message?->getMedia()[0] ?? null;
				if ($image === null) {
					$failed[] = ['path' => $path, 'error' => $result->error ?? 'No image in the response.'];
					continue;
				}
				$requests ??= self::readRequests($client, $job->getRawResponse());
				try {
					$item = $this->saveResult($path, $image->getData(), $requests[$path]['prompt'] ?? '');
				} catch (\InvalidArgumentException|\RuntimeException $e) {
					$failed[] = ['path' => $path, 'error' => $e->getMessage()];
					continue;
				}
				if (!$item['alreadySaved']) {
					$usage = ($image->getRawResponse() ?? [])['usage'] ?? null;
					$model = $requests[$path]['model'] ?? $this->defaultModel;
					$costs[] = $item['cost'] = $this->meter->record($model, self::extractTokens($usage), self::BatchShare)['cost'];
				}
				$saved[] = $item;
			}
		}

		[$sheet, $shown] = self::createSheet(array_column($saved, 'path'));
		if ($sheet !== null && $shown < count($saved)) {
			$state['note'] = "The contact sheet shows only the first $shown images.";
		}

		return $state + [
			'images' => $saved,
			'failed' => $failed,
			// unknown when the price of any image is
			'cost' => in_array(null, $costs, true) ? null : round(array_sum($costs), 6),
			'sessionCost' => $this->meter->getTotal(),
			'preview' => $sheet,
		];
	}


	private function checkModel(?string $model): string
	{
		$model ??= $this->defaultModel;
		return str_starts_with($model, self::ModelPrefix)
			? $model
			: throw new \InvalidArgumentException("Model '$model' is not supported, available: " . self::ModelPrefix . '*.');
	}


	/**
	 * @return array{string, string, string}  the image, its prompt file and the format
	 */
	private function resolveOutput(string $path, ?string $background): array
	{
		$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		$format = self::Formats[$extension]
			?? throw new \InvalidArgumentException("Path '$path' must end with one of: " . implode(', ', array_keys(self::Formats)) . '.');
		if ($background === 'transparent' && $format === 'jpeg') {
			throw new \InvalidArgumentException("JPEG has no transparent background, path '$path' must end with .png or .webp.");
		}
		$target = $this->sandbox->resolveWritable($path);
		return [$target, substr($target, 0, -strlen($extension)) . 'txt', $format];
	}


	/**
	 * Saves the image under its name, or under a numbered one when somebody took the name since;
	 * a paid image is never lost. An identical image already there means it was collected before.
	 * @return array{path: string, promptFile: string, alreadySaved: bool, renamed?: bool, problem?: string}
	 */
	private function saveResult(string $target, string $data, string $prompt): array
	{
		$target = $this->sandbox->resolveWritable($target);
		$extension = pathinfo($target, PATHINFO_EXTENSION);
		$base = substr($target, 0, -strlen($extension) - 1);
		for ($n = 1;; $n++) {
			$path = $n === 1 ? $target : "$base-$n.$extension";
			$promptPath = ($n === 1 ? $base : "$base-$n") . '.txt';
			if (@file_get_contents($path) === $data) { // @ - a missing file is just not the same
				return ['path' => $path, 'promptFile' => $promptPath, 'alreadySaved' => true];
			}

			$reserved = [];
			try {
				$reserved[] = $imageFile = ReservedFile::reserve($path);
				$reserved[] = $promptFile = ReservedFile::reserve($promptPath);
			} catch (\InvalidArgumentException) {
				foreach ($reserved as $file) {
					$file->release();
				}
				continue;
			}
			try {
				$imageFile->write($data);
			} catch (\Throwable $e) {
				$imageFile->release();
				$promptFile->release();
				throw $e;
			}
			$problem = self::writePrompt($promptFile, $prompt);
			return ['path' => $path, 'promptFile' => $promptPath, 'alreadySaved' => false]
				+ ($n > 1 ? ['renamed' => true] : [])
				+ ($problem === null ? [] : ['problem' => $problem]);
		}
	}


	/**
	 * Writes the prompt beside a saved image, or returns what went wrong: the image is paid and stays.
	 */
	private static function writePrompt(ReservedFile $file, string $prompt): ?string
	{
		try {
			$file->write($prompt);
			return null;
		} catch (\RuntimeException $e) {
			$file->release();
			return $e->getMessage();
		}
	}


	/**
	 * @return list<array<string, mixed>>
	 */
	private function listBatches(OpenAI\Client $client): array
	{
		$list = [];
		$since = time() - self::ListedDays * 86400;
		foreach ($client->listBatches() as $job) {
			$data = $job->getRawResponse();
			if (($data['created_at'] ?? 0) < $since) {
				break;
			} elseif (($data['metadata']['client'] ?? null) === self::BatchTag) {
				$list[] = [
					'id' => $job->getId(),
					'status' => $data['status'] ?? '?',
					'counts' => self::countRequests([$job]),
					'createdAt' => $job->getCreatedAt()?->format(DATE_ATOM),
					'files' => $data['metadata']['files'] ?? null,
				];
			}
		}
		return $list;
	}


	/**
	 * The prompt and the model of each request, read back from the input file of the job.
	 * @param  mixed[]  $job
	 * @return array<string, array{prompt: string, model: ?string}>  keyed by the target path
	 */
	private static function readRequests(OpenAI\Client $client, array $job): array
	{
		$requests = [];
		if (is_string($job['input_file_id'] ?? null)) {
			foreach ($client->streamLines('files/' . $job['input_file_id'] . '/content') as $line) {
				$request = json_decode($line, associative: true);
				if (is_string($request['custom_id'] ?? null) && is_string($request['body']['prompt'] ?? null)) {
					$requests[$request['custom_id']] = [
						'prompt' => $request['body']['prompt'],
						'model' => is_string($request['body']['model'] ?? null) ? $request['body']['model'] : null,
					];
				}
			}
		}
		return $requests;
	}


	/**
	 * @param  list<OpenAI\BatchResponse>  $jobs
	 * @return array{total: int, completed: int, failed: int}
	 */
	private static function countRequests(array $jobs): array
	{
		$counts = ['total' => 0, 'completed' => 0, 'failed' => 0];
		foreach ($jobs as $job) {
			foreach ($counts as $key => $count) {
				$counts[$key] = $count + (int) ($job->getRawResponse()['request_counts'][$key] ?? 0);
			}
		}
		return $counts;
	}


	/**
	 * The files of a job for its metadata, which takes at most 512 characters.
	 * @param  list<string>  $paths
	 */
	private static function summarize(array $paths): string
	{
		$text = dirname($paths[0]) . ': ' . implode(', ', array_map(basename(...), $paths));
		return mb_strlen($text) > 512 ? mb_substr($text, 0, 511) . '…' : $text;
	}


	/**
	 * @return ?array<string, int>
	 */
	private static function extractTokens(mixed $usage): ?array
	{
		return is_array($usage)
			? [
				'inputText' => $usage['input_tokens_details']['text_tokens'] ?? $usage['input_tokens'] ?? 0,
				'inputImage' => $usage['input_tokens_details']['image_tokens'] ?? 0,
				'outputImage' => $usage['output_tokens_details']['image_tokens'] ?? $usage['output_tokens'] ?? 0,
				'outputText' => $usage['output_tokens_details']['text_tokens'] ?? 0,
			]
			: null;
	}


	/**
	 * A small WebP of the image, or null when GD cannot read it or was built without WebP.
	 */
	private static function createPreview(string $data): ?string
	{
		$image = @imagecreatefromstring($data); // @ - GD reports an unreadable image by a warning too
		if ($image === false || !function_exists('imagewebp')) {
			return null;
		}

		$scale = min(1, self::PreviewSize / max(imagesx($image), imagesy($image)));
		$preview = imagescale($image, max(1, (int) round(imagesx($image) * $scale)));
		imagesavealpha($preview, enable: true);
		return self::encodeWebp($preview);
	}


	/**
	 * One WebP with the images side by side and their names, so a batch costs one picture of context.
	 * The images are read one by one, a whole batch would not fit into the memory; those that would make
	 * the sheet too tall are left out.
	 * @param  list<string>  $files
	 * @return array{?string, int}  the sheet and the number of images on it
	 */
	private static function createSheet(array $files): array
	{
		if (!$files || !function_exists('imagewebp')) {
			return [null, 0];
		}

		$cell = self::SheetCell;
		$label = 14;
		// cells take the proportions of the images, up to twice as tall as wide
		$cellHeight = 1;
		foreach ($files as $file) {
			[$width, $height] = @getimagesize($file) ?: [1, 1]; // @ an unreadable image stays a blank cell
			$cellHeight = max($cellHeight, min(2 * $cell, (int) round($height * $cell / max(1, $width))));
		}

		$columns = min(self::SheetColumns, count($files));
		$files = array_slice($files, 0, $columns * intdiv(self::SheetMaxHeight, $cellHeight + $label));
		$rows = max(1, (int) ceil(count($files) / $columns));
		$sheet = imagecreatetruecolor($columns * $cell, $rows * ($cellHeight + $label));
		imagefill($sheet, 0, 0, (int) imagecolorallocate($sheet, 255, 255, 255));
		$black = (int) imagecolorallocate($sheet, 0, 0, 0);
		foreach ($files as $i => $file) {
			$x = ($i % $columns) * $cell;
			$y = intdiv($i, $columns) * ($cellHeight + $label);
			$image = @imagecreatefromstring((string) @file_get_contents($file)); // @ an unreadable image stays a blank cell
			if ($image !== false) {
				$scale = min($cell / imagesx($image), $cellHeight / imagesy($image));
				$width = max(1, (int) round(imagesx($image) * $scale));
				$height = max(1, (int) round(imagesy($image) * $scale));
				imagecopyresampled(
					$sheet,
					$image,
					$x,
					$y + intdiv($cellHeight - $height, 2),
					0,
					0,
					$width,
					$height,
					imagesx($image),
					imagesy($image),
				);
			}
			imagestring($sheet, 2, $x + 2, $y + $cellHeight, basename($file), $black);
			unset($image); // otherwise it stays in the memory while the next one is read
		}
		return [self::encodeWebp($sheet), count($files)];
	}


	private static function encodeWebp(\GdImage $image): string
	{
		ob_start();
		imagewebp($image, quality: 75);
		return (string) ob_get_clean();
	}
}

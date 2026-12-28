<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use Mcp\Schema\Content\ImageContent;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\{McpTool, Schema};
use function is_string;


final readonly class ImageTools
{
	public const Instructions = <<<'TEXT'
		generate_image creates an image with an OpenAI image model and saves it to the absolute path you name.
		Show the final prompt to the user first. Only the user judges the quality of an image: show the result
		and ask, never decide on your own that it is good enough or generate another one unasked.
		An existing file is never overwritten, so a new version needs a new name. The prompt is saved beside
		the image in a .txt file of the same name, which must not exist either.
		submit_image_batch sends several images as one batch job at half the price; it usually finishes
		within minutes, at worst within 24 hours. Prefer it whenever the user does not need the images
		this very moment, and keep generate_image for working on a single image. A prompt shared by the
		images goes once into promptPrefix. get_image_batch saves the images of a finished batch and shows
		them on one contact sheet; without an id it lists the recent batches, so a later session can collect
		them too. When a batch is not finished, do not poll: schedule one later check if your client can,
		otherwise tell the user to ask for it later.
		TEXT;


	public function __construct(
		private ImageGenerator $generator,
	) {
	}


	/**
	 * Generate an image with an AI model and save it to a file. Every call costs money: make it only
	 * with the explicit consent of the user, after showing the final prompt.
	 * Without reference images it creates a new picture, with them it edits them or works from them.
	 * High quality with references can take minutes. Returns the description of the result with its cost in USD
	 * and a small preview.
	 * @param string $prompt  Complete description of the image
	 * @param string $path  Absolute path of a new file ending in .png, .jpg, .jpeg or .webp, which also decides the format
	 * @param string[] $referenceImages  Absolute paths of PNG, JPEG or WebP images to edit or work from, at most 16
	 * @param ?string $size  WIDTHxHEIGHT, e.g. 1536x1024 (default: chosen by the model). The gpt-image-2 family takes
	 *   any size with both sides multiples of 16, at most 3840 px and 3:1, and 655 360 to 8 294 400 pixels;
	 *   older models only 1024x1024, 1536x1024 and 1024x1536
	 * @param ?string $quality  Cost and detail grow with it (default: chosen by the model)
	 * @param ?string $background  transparent needs .png or .webp (default: chosen by the model)
	 * @param ?string $model  Model id starting with gpt-image- (default: configured on the server)
	 * @return array<mixed>
	 */
	#[McpTool(
		name: 'generate_image',
		title: 'Generate an image',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true),
	)]
	public function generateImage(
		string $prompt,
		string $path,
		#[Schema(maxItems: 16)]
		array $referenceImages = [],
		#[Schema(pattern: '^\d+x\d+$')]
		?string $size = null,
		#[Schema(enum: ['low', 'medium', 'high', null])]
		?string $quality = null,
		#[Schema(enum: ['transparent', 'opaque', null])]
		?string $background = null,
		?string $model = null,
	): array
	{
		return self::withPreview($this->generator->generate(
			$prompt,
			$path,
			array_values($referenceImages),
			$size,
			$quality,
			$background,
			$model,
		));
	}


	/**
	 * Submit several images as one batch job at half the price of generate_image. It usually finishes within
	 * minutes, at worst within 24 hours; collect the images with get_image_batch. Every image costs money:
	 * submit only with the explicit consent of the user, after showing the prompts. Everything is checked
	 * before sending, no file is created until the images are collected. Returns the id of the batch.
	 * @param list<array{path: string, prompt: string, referenceImages?: list<string>, size?: string, quality?: string, background?: string}> $images
	 *   The images, each with its own path and prompt; the other fields override the shared ones
	 * @param string $promptPrefix  Text put before the prompt of every image, such as a shared description of the style
	 * @param string[] $referenceImages  Absolute paths of PNG, JPEG or WebP images to work from, at most 16,
	 *   for every image that names none of its own
	 * @param ?string $size  WIDTHxHEIGHT for every image, the same rules as in generate_image
	 * @param ?string $quality  For every image; cost and detail grow with it
	 * @param ?string $background  For every image; transparent needs .png or .webp
	 * @param ?string $model  Model id starting with gpt-image-, one for the whole batch (default: configured on the server)
	 * @return array<mixed>
	 */
	#[McpTool(
		name: 'submit_image_batch',
		title: 'Submit a batch of images',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true),
	)]
	public function submitImageBatch(
		#[Schema(minItems: 1, items: [
			'type' => 'object',
			'properties' => [
				'path' => ['type' => 'string', 'description' => 'Absolute path of a new file ending in .png, .jpg, .jpeg or .webp'],
				'prompt' => ['type' => 'string', 'description' => 'What this image shows, after promptPrefix'],
				'referenceImages' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 16],
				'size' => ['type' => 'string', 'pattern' => '^\d+x\d+$'],
				'quality' => ['type' => 'string', 'enum' => ['low', 'medium', 'high']],
				'background' => ['type' => 'string', 'enum' => ['transparent', 'opaque']],
			],
			'required' => ['path', 'prompt'],
			'additionalProperties' => false,
		])]
		array $images,
		string $promptPrefix = '',
		#[Schema(maxItems: 16)]
		array $referenceImages = [],
		#[Schema(pattern: '^\d+x\d+$')]
		?string $size = null,
		#[Schema(enum: ['low', 'medium', 'high', null])]
		?string $quality = null,
		#[Schema(enum: ['transparent', 'opaque', null])]
		?string $background = null,
		?string $model = null,
	): array
	{
		return $this->generator->submitBatch(
			$images,
			$promptPrefix,
			array_values($referenceImages),
			$size,
			$quality,
			$background,
			$model,
		);
	}


	/**
	 * Check a batch from submit_image_batch and, once it has ended, save its images with their prompts and
	 * show them on one contact sheet, of a large batch only the first ones. Collecting again saves nothing twice;
	 * a name taken in the meantime gets a number. Without an id it lists the batches of the last 7 days. Costs nothing by itself.
	 * @param ?string $id  Id returned by submit_image_batch
	 * @param int $wait  Seconds to wait for an unfinished batch, at most 100
	 * @param bool $cancel  Cancel the batch if it still runs; images finished before still count and are saved
	 * @return array<mixed>
	 */
	#[McpTool(
		name: 'get_image_batch',
		title: 'Collect a batch of images',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true),
	)]
	public function getImageBatch(
		?string $id = null,
		#[Schema(minimum: 0, maximum: 100)]
		int $wait = 0,
		bool $cancel = false,
	): array
	{
		return self::withPreview($this->generator->collectBatch($id, $wait, $cancel));
	}


	/**
	 * @param  array<string, mixed>  $result
	 * @return array<mixed>
	 */
	private static function withPreview(array $result): array
	{
		$preview = $result['preview'] ?? null;
		unset($result['preview']);
		return is_string($preview)
			? [$result, ImageContent::fromString($preview, 'image/webp')]
			: $result;
	}
}

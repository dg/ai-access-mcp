<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Attribute\{McpTool, Schema};


final readonly class TextBatchTools
{
	public const Instructions = <<<'TEXT'
		submit_text_batch sends many requests to Gemini as one batch job at half the price of generate_text; it
		usually finishes within minutes, at worst within 24 hours. Prefer it for many independent texts the user
		does not need this very moment, with a shared input in context. get_text_batch saves the answers of
		a finished batch; when it is not finished, do not poll, schedule one later check if your client can,
		otherwise tell the user to ask for it later.
		TEXT;


	public function __construct(
		private TextGenerator $generator,
	) {
	}


	/**
	 * Submit many requests to Gemini as one batch job at half the price of generate_text. It usually finishes
	 * within minutes, at worst within 24 hours; collect the answers with get_text_batch. Every request costs money:
	 * submit only with the explicit consent of the user. Everything is checked before sending, no file is created
	 * until the answers are collected. Files reach the model the same way as in generate_text.
	 * `context` is stored together with the instructions in a cache every request reads; it is deleted once the
	 * answers are collected, at the latest after a day, and its storage is paid by the hour.
	 * Returns the id of the batch.
	 * @param list<array{outputFile: string, prompt: string, files?: list<string>}> $requests
	 *   The requests, each answered into its own file; either these or requestsFile
	 * @param ?string $requestsFile  Absolute path of a JSON file with the array of requests, for a batch prepared by a script
	 * @param ?string $instructions  System instruction of every request
	 * @param ?string $model  Model id starting with gemini-, one for the whole batch (default: configured on the server)
	 * @param ?string $effort  How hard the model thinks
	 * @param ?int $maxOutputTokens  Limit of every answer, thinking included (default: 65536)
	 * @param string[] $context  Absolute paths of text files shared by the requests
	 * @param ?array<string, mixed> $responseSchema  JSON Schema of every answer
	 * @return array<mixed>
	 */
	#[McpTool(
		name: 'submit_text_batch',
		title: 'Submit a batch of texts',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true),
	)]
	public function submitTextBatch(
		#[Schema(items: TextGenerator::RequestSchema)]
		array $requests = [],
		?string $requestsFile = null,
		?string $instructions = null,
		?string $model = null,
		#[Schema(enum: ['none', 'low', 'medium', 'high', null])]
		?string $effort = null,
		#[Schema(minimum: 1)]
		?int $maxOutputTokens = null,
		array $context = [],
		?array $responseSchema = null,
	): array
	{
		if ($requests && $requestsFile !== null) {
			throw new \InvalidArgumentException('Give either requests or requestsFile, not both.');
		}

		return $this->generator->submitBatch(
			$requestsFile === null ? $requests : $this->generator->readRequests($requestsFile),
			$instructions,
			$model,
			$effort,
			$maxOutputTokens,
			array_values($context),
			$responseSchema,
		);
	}


	/**
	 * Check a batch from submit_text_batch and, once it has ended, save its answers into their files.
	 * Collecting again saves nothing twice; a name taken in the meantime gets a number. `problem` of a text
	 * reports an unfinished answer; whether an answer matches a schema is not checked. Without an id it lists
	 * the batches of the last 7 days, those of other programs of the account too. Costs nothing by itself.
	 * @param ?string $id  Id returned by submit_text_batch
	 * @param int $wait  Seconds to wait for an unfinished batch, at most 100
	 * @param bool $cancel  Cancel the batch if it still runs; Gemini then returns none of its answers, not even the finished ones
	 * @return array<mixed>
	 */
	#[McpTool(
		name: 'get_text_batch',
		title: 'Collect a batch of texts',
		annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true),
	)]
	public function getTextBatch(
		?string $id = null,
		#[Schema(minimum: 0, maximum: 100)]
		int $wait = 0,
		bool $cancel = false,
	): array
	{
		return $this->generator->collectBatch($id, $wait, $cancel);
	}
}

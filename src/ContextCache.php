<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use AIAccess;
use AIAccess\Provider\Gemini;


/**
 * Keeps one explicit cache of Gemini, the context and the instructions of the current series of calls.
 * A cache for other content replaces it, and a cache about to expire is made anew.
 */
final class ContextCache
{
	/** seconds the provider keeps a cache */
	private const Ttl = 3600;

	/** seconds the provider keeps a cache of a batch job, which may take a day */
	private const BatchTtl = 86400;

	/** seconds before the expiry when a cache is no longer used, as long as the longest call, so it cannot vanish during it */
	private const ExpiryMargin = 1200;

	/** @var ?array{key: string, name: string, client: Gemini\Client, createdAt: int} */
	private ?array $current = null;


	public function __construct(
		private readonly int $ttl = self::Ttl,
	) {
	}


	/**
	 * Returns the name of the cache and how it was obtained. When the provider refuses to make one
	 * (the content is too short, say), the name is null and the call goes on without it.
	 * @return array{name: ?string, status: string, error?: string}
	 */
	public function obtain(Gemini\Client $client, string $model, string $instructions, string $context): array
	{
		$key = hash('xxh128', "$model\0$instructions\0$context");
		$current = $this->current;
		if ($current !== null && $current['key'] === $key && time() < $current['createdAt'] + $this->ttl - self::ExpiryMargin) {
			return ['name' => $current['name'], 'status' => 'reused'];
		}

		$this->delete();
		$result = self::create($client, $model, $instructions, $context, $this->ttl);
		if ($result['name'] !== null) {
			$this->current = ['key' => $key, 'name' => $result['name'], 'client' => $client, 'createdAt' => time()];
		}
		return $result;
	}


	/**
	 * Makes a cache for a batch job. The job runs on after this process ends, so the cache belongs
	 * to it and whoever collects the job deletes the cache by discard().
	 * @return array{name: ?string, status: string, error?: string}
	 */
	public function createForBatch(Gemini\Client $client, string $model, string $instructions, string $context): array
	{
		return self::create($client, $model, $instructions, $context, self::BatchTtl);
	}


	/**
	 * @return array{name: ?string, status: string, error?: string}
	 */
	private static function create(
		Gemini\Client $client,
		string $model,
		string $instructions,
		string $context,
		int $ttl,
	): array
	{
		try {
			$name = $client->createCachedContent($context, $instructions !== '' ? $instructions : null, $ttl, $model);
			return ['name' => $name, 'status' => 'created'];
		} catch (AIAccess\ServiceException $e) {
			return ['name' => null, 'status' => 'failed', 'error' => $e->getMessage()];
		}
	}


	public function delete(): void
	{
		if ($this->current !== null) {
			self::discard($this->current['client'], $this->current['name']);
			$this->current = null;
		}
	}


	/**
	 * What cannot be deleted expires by itself.
	 */
	public static function discard(Gemini\Client $client, string $name): void
	{
		try {
			$client->deleteCachedContent($name);
		} catch (AIAccess\ServiceException) {
		}
	}
}

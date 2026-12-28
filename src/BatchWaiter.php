<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use AIAccess\Batch\{Response, Service, Status};
use AIAccess\ServiceException;


/**
 * Waits for batch jobs of a provider, never longer than an assistant waits for a tool, or cancels them.
 */
final class BatchWaiter
{
	/** what to tell the assistant about a job that still runs */
	public const NotFinished = 'Not finished yet. Do not poll: schedule one later check if you can, otherwise tell the user to ask later.';

	/** seconds */
	private const PollInterval = 10;

	/** seconds */
	private const MaxWait = 100;


	/**
	 * Retrieves the jobs, asking again for up to $wait seconds while any of them runs.
	 * @template T of Response
	 * @param  \Closure(string): T  $retrieve
	 * @param  list<string>  $ids
	 * @return list<T>
	 */
	public static function waitFor(\Closure $retrieve, array $ids, int $wait): array
	{
		$deadline = time() + min(max($wait, 0), self::MaxWait);
		for (;;) {
			$jobs = array_map($retrieve, $ids);
			if (!self::isRunning($jobs) || time() + self::PollInterval > $deadline) {
				return $jobs;
			}
			sleep(self::PollInterval);
		}
	}


	/**
	 * @param  list<Response>  $jobs
	 */
	public static function isRunning(array $jobs): bool
	{
		return array_any($jobs, fn($job) => $job->getStatus() === Status::InProgress);
	}


	/**
	 * Cancels those of the jobs that still run, each on its own. One that has ended is left alone:
	 * Gemini would throw away its answers, which are paid.
	 * @param  list<string>  $ids
	 * @return ?string  what was not cancelled and why
	 */
	public static function cancel(Service $client, array $ids): ?string
	{
		$problems = [];
		foreach ($ids as $id) {
			try {
				if (self::isRunning([$client->retrieveBatch($id)])) {
					$client->cancelBatch($id);
				}
			} catch (ServiceException $e) {
				$problems[] = "Job $id was not cancelled: {$e->getMessage()}";
			}
		}
		return $problems ? implode(' ', $problems) : null;
	}
}

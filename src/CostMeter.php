<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use Nette\Neon\Neon;


/**
 * Prices the calls by a price list and adds them up for the life of the server process.
 */
final class CostMeter
{
	/** how many times more the input costs when it has more tokens than the `long` of the model, with all providers */
	private const LongInputRate = 2.0;

	/** the same for the output of such a request */
	private const LongOutputRate = 1.5;

	private float $total = 0.0;


	public function __construct(
		/** @var array<string, list<array<string, float|string>>> model => periods of prices */
		private readonly array $prices,
		private readonly ?string $today = null,
	) {
	}


	public static function fromFile(string $file): self
	{
		return new self(Neon::decodeFile($file));
	}


	/**
	 * Prices one request, its size may decide the price.
	 * @param  ?array<string, int>  $tokens  kind of tokens => count, null when the provider reported none
	 * @param  float  $share  part of the listed price actually charged, such as half for a batch; reading a cache costs in full
	 * @return array{cost: ?float, sessionCost: float}
	 */
	public function record(string $model, ?array $tokens, float $share = 1.0): array
	{
		$cost = $tokens === null ? null : $this->calculate($model, $tokens, $share);
		$this->total += $cost ?? 0.0;
		return ['cost' => $cost, 'sessionCost' => $this->getTotal()];
	}


	public function getTotal(): float
	{
		return round($this->total, 6);
	}


	/**
	 * Prices tokens without adding them to the sum.
	 * @param  array<string, int>  $tokens
	 */
	public function estimate(string $model, array $tokens): ?float
	{
		return $this->calculate($model, $tokens);
	}


	/**
	 * @param  array<string, int>  $tokens
	 */
	private function calculate(string $model, array $tokens, float $share = 1.0): ?float
	{
		$prices = $this->findPrices($model);
		if ($prices === null) {
			return null;
		}

		$input = ($tokens['input'] ?? 0) + ($tokens['cachedInput'] ?? 0) + ($tokens['cacheWrite'] ?? 0);
		[$inputRate, $outputRate] = isset($prices['long']) && $input > $prices['long']
			? [self::LongInputRate, self::LongOutputRate]
			: [1.0, 1.0];
		$sum = 0.0;
		foreach ($tokens as $kind => $count) {
			if ($count > 0) {
				if (!isset($prices[$kind])) {
					return null;
				}
				$sum += $count
					* (float) $prices[$kind]
					* ($kind === 'output' ? $outputRate : $inputRate)
					* ($kind === 'cachedInput' ? 1.0 : $share);
			}
		}
		return round($sum / 1_000_000, 6);
	}


	/**
	 * @return ?array<string, float|string>
	 */
	private function findPrices(string $model): ?array
	{
		$today = $this->today ?? date('Y-m-d');
		$periods = $this->prices[$model]
			?? $this->prices[preg_replace('~-\d{4}-\d{2}-\d{2}$~', '', $model)]
			?? [];
		return array_find($periods, fn($period) => !isset($period['until']) || $period['until'] >= $today);
	}
}

<?php declare(strict_types=1);

namespace AIAccess\Mcp;

use const PHP_OS_FAMILY;


/**
 * Decides which files the tools may read and write. A writable root is readable too. Denied paths
 * (key files and their directories) and files named like a secret are refused under any root.
 */
final readonly class Sandbox
{
	/** names under which secrets are usually kept */
	private const SecretNames = [
		'.env*', '*.env', 'secrets.neon', 'deployment.ini', '*.pem', '*.key', '*.p12', '*.pfx', 'id_rsa', 'id_ecdsa', 'id_ed25519',
	];

	/** bytes, a larger file would exhaust the memory of the process before a provider refused it */
	private const MaxFileSize = 50_000_000;

	/** @var list<string> */
	private array $readRoots;

	/** @var list<string> */
	private array $writeRoots;

	/** @var list<string> */
	private array $denied;

	/** @var list<string> */
	private array $deniedNames;


	/**
	 * @param  list<string>  $readRoots  existing directories
	 * @param  list<string>  $writeRoots  existing directories
	 * @param  list<string>  $denied  files or directories that are never accessible
	 * @param  list<string>  $deniedNames  names of files that are never accessible, with wildcards * and ?
	 */
	public function __construct(array $readRoots, array $writeRoots, array $denied = [], array $deniedNames = [])
	{
		$this->writeRoots = array_map(self::resolveRoot(...), $writeRoots);
		$this->readRoots = array_values(array_unique([...array_map(self::resolveRoot(...), $readRoots), ...$this->writeRoots]));
		$this->denied = array_map(fn(string $path) => strtolower(self::normalize(realpath($path) ?: $path)), $denied);
		$this->deniedNames = array_map(strtolower(...), [...self::SecretNames, ...$deniedNames]);
	}


	/**
	 * Returns the real path of an existing file the tools may read.
	 */
	public function resolveReadable(string $path): string
	{
		if (!self::isAbsolute($path)) {
			throw new \InvalidArgumentException("Path '$path' must be absolute.");
		} elseif (self::isRemote($path) && !self::isUnderRoot($path, $this->readRoots)) {
			throw new \InvalidArgumentException("Reading '$path' is not allowed. " . self::describeRoots('readable', $this->readRoots));
		}
		$real = realpath($path);
		if ($real === false || !is_file($real)) {
			throw new \InvalidArgumentException("File '$path' does not exist.");
		}

		$real = strtr($real, '\\', '/');
		if ($this->isDenied($real) || $this->hasSecretName($path)) { // a link may lead to a file of an innocent name
			throw new \InvalidArgumentException("Reading '$path' is not allowed. The file may hold a secret.");
		} elseif (!self::isUnderRoot($real, $this->readRoots)) {
			throw new \InvalidArgumentException("Reading '$path' is not allowed. " . self::describeRoots('readable', $this->readRoots));
		} elseif (filesize($real) > self::MaxFileSize) {
			throw new \InvalidArgumentException("File '$path' is larger than " . self::MaxFileSize / 1_000_000 . ' MB.');
		}
		return $real;
	}


	/**
	 * Returns the path of a file the tools may create, resolved through the directories that already exist.
	 */
	public function resolveWritable(string $path): string
	{
		$path = strtr($path, '\\', '/');
		if (!self::isAbsolute($path)) {
			throw new \InvalidArgumentException("Path '$path' must be absolute.");
		} elseif (array_intersect(explode('/', $path), ['.', '..'])) {
			throw new \InvalidArgumentException("Path '$path' must not contain '.' or '..' segments.");
		} elseif (self::isRemote($path) && !self::isUnderRoot($path, $this->writeRoots)) {
			throw new \InvalidArgumentException("Writing '$path' is not allowed. " . self::describeRoots('writable', $this->writeRoots));
		}

		$missing = [basename($path)];
		$dir = dirname($path);
		while (!is_dir($dir) && dirname($dir) !== $dir) {
			array_unshift($missing, basename($dir));
			$dir = dirname($dir);
		}
		$resolved = rtrim(strtr((string) realpath($dir), '\\', '/'), '/') . '/' . implode('/', $missing);

		if ($this->isDenied($resolved)) {
			throw new \InvalidArgumentException("Writing '$path' is not allowed. The name or the directory is kept for secrets.");
		} elseif (!self::isUnderRoot($resolved, $this->writeRoots)) {
			throw new \InvalidArgumentException("Writing '$path' is not allowed. " . self::describeRoots('writable', $this->writeRoots));
		}
		return $resolved;
	}


	/**
	 * The case never matters here, a file system may ignore it on any platform.
	 */
	private function isDenied(string $path): bool
	{
		return $this->hasSecretName($path)
			|| array_any($this->denied, fn($denied) => self::isWithin(strtolower($path), $denied));
	}


	private function hasSecretName(string $path): bool
	{
		$name = strtolower(basename($path));
		return array_any($this->deniedNames, fn($pattern) => fnmatch($pattern, $name));
	}


	/**
	 * @param  list<string>  $roots
	 */
	private static function isUnderRoot(string $path, array $roots): bool
	{
		$path = self::normalize($path);
		return array_any($roots, fn($root) => self::isWithin($path, self::normalize($root)));
	}


	/**
	 * @param  list<string>  $roots
	 */
	private static function describeRoots(string $kind, array $roots): string
	{
		return $roots
			? ucfirst($kind) . ' roots: ' . implode(', ', $roots) . '.'
			: "No $kind roots are configured.";
	}


	private static function resolveRoot(string $root): string
	{
		$real = realpath($root);
		return $real !== false && is_dir($real)
			? rtrim(strtr($real, '\\', '/'), '/')
			: throw new \InvalidArgumentException("Root '$root' is not an existing directory.");
	}


	private static function isWithin(string $path, string $dir): bool
	{
		return $path === $dir || str_starts_with($path, $dir . '/');
	}


	/**
	 * Form for comparison: forward slashes, no trailing slash, case folded where the file system ignores case.
	 */
	private static function normalize(string $path): string
	{
		$path = rtrim(strtr($path, '\\', '/'), '/');
		return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
	}


	private static function isAbsolute(string $path): bool
	{
		return (bool) preg_match('#^([a-z]:)?[/\\\]#i', $path);
	}


	/**
	 * Windows logs in to the computer named by such a path as soon as anything asks about the file, so it must be
	 * refused before that.
	 */
	private static function isRemote(string $path): bool
	{
		return (bool) preg_match('#^[/\\\]{2}#', $path);
	}
}

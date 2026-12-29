<?php declare(strict_types=1);

use AIAccess\Mcp\Sandbox;
use Tester\Assert;

require __DIR__ . '/bootstrap.php';


$dir = getTempDir();
foreach (['docs', 'libs/src', 'keys'] as $sub) {
	mkdir("$dir/$sub", recursive: true);
}
file_put_contents("$dir/docs/page.texy", 'page');
file_put_contents("$dir/libs/src/Lib.php", 'lib');
file_put_contents("$dir/libs/.env", 'secret');
file_put_contents("$dir/keys/openai.txt", 'key');
file_put_contents("$dir/outside.txt", 'outside');

$sandbox = new Sandbox(
	readRoots: ["$dir/libs", "$dir/keys"],
	writeRoots: ["$dir/docs"],
	denied: ["$dir/keys"],
);


test('reading under a read root or a write root', function () use ($sandbox, $dir) {
	Assert::same("$dir/libs/src/Lib.php", $sandbox->resolveReadable("$dir/libs/src/Lib.php"));
	Assert::same("$dir/docs/page.texy", $sandbox->resolveReadable("$dir/docs/page.texy"));
	Assert::same("$dir/libs/src/Lib.php", $sandbox->resolveReadable("$dir/docs/../libs/src/Lib.php"));
});


test('reading is refused outside the roots, in denied paths and for .env', function () use ($sandbox, $dir) {
	Assert::exception(
		fn() => $sandbox->resolveReadable("$dir/outside.txt"),
		InvalidArgumentException::class,
		"Reading '%a%outside.txt' is not allowed.%a%",
	);
	Assert::exception(fn() => $sandbox->resolveReadable("$dir/keys/openai.txt"), InvalidArgumentException::class, '%a%not allowed%a%');
	Assert::exception(fn() => $sandbox->resolveReadable("$dir/libs/.env"), InvalidArgumentException::class, '%a%not allowed%a%');
	Assert::exception(fn() => $sandbox->resolveReadable("$dir/docs/../outside.txt"), InvalidArgumentException::class, '%a%not allowed%a%');
});


test('a file named like a secret is refused under any root, whatever the case', function () use ($dir) {
	$sandbox = new Sandbox(["$dir/libs"], ["$dir/libs"], ["$dir/libs/PRIVATE"], ['*.token', 'Passwords.*']);
	@mkdir("$dir/libs/private"); // @ may exist
	$names = [
		'.env.local', '.ENV', 'prod.env', 'secrets.neon', 'Secrets.neon', 'deployment.ini', 'server.pem', 'server.key', 'id_rsa',
		'api.token', 'passwords.txt', 'private/notes.txt',
	];
	foreach ($names as $name) {
		file_put_contents("$dir/libs/$name", 'secret');
		Assert::exception(
			fn() => $sandbox->resolveReadable("$dir/libs/$name"),
			InvalidArgumentException::class,
			"Reading '$dir/libs/$name' is not allowed. The file may hold a secret.",
		);
		Assert::exception(
			fn() => $sandbox->resolveWritable("$dir/libs/$name"),
			InvalidArgumentException::class,
			"Writing '$dir/libs/$name' is not allowed. The name or the directory is kept for secrets.",
		);
	}

	foreach (['environment.txt', 'secrets.md', 'keys.txt', 'privateer.txt'] as $name) {
		file_put_contents("$dir/libs/$name", 'public');
		Assert::same("$dir/libs/$name", $sandbox->resolveReadable("$dir/libs/$name"));
	}
});


test('reading needs an existing file and an absolute path', function () use ($sandbox, $dir) {
	Assert::exception(fn() => $sandbox->resolveReadable("$dir/libs/missing.php"), InvalidArgumentException::class, '%a%does not exist%a%');
	Assert::exception(fn() => $sandbox->resolveReadable("$dir/libs"), InvalidArgumentException::class, '%a%does not exist%a%');
	Assert::exception(fn() => $sandbox->resolveReadable('libs/src/Lib.php'), InvalidArgumentException::class, '%a%must be absolute%a%');
});


test('reading is refused for a file over 50 MB', function () use ($sandbox, $dir) {
	new SplFileObject("$dir/libs/large.bin", 'w')->ftruncate(50_000_001);
	Assert::exception(
		fn() => $sandbox->resolveReadable("$dir/libs/large.bin"),
		InvalidArgumentException::class,
		"File '%a%large.bin' is larger than 50 MB.",
	);
});


test('writing under a write root, also into directories that do not exist yet', function () use ($sandbox, $dir) {
	Assert::same("$dir/docs/out.texy", $sandbox->resolveWritable("$dir/docs/out.texy"));
	Assert::same("$dir/docs/a/b/out.png", $sandbox->resolveWritable("$dir/docs/a/b/out.png"));
	Assert::same("$dir/docs/out.texy", $sandbox->resolveWritable(strtr("$dir/docs/out.texy", '/', '\\')));
});


test('writing is refused under a read root, outside the roots and with dot segments', function () use ($sandbox, $dir) {
	Assert::exception(
		fn() => $sandbox->resolveWritable("$dir/libs/out.txt"),
		InvalidArgumentException::class,
		"Writing '%a%' is not allowed.%a%",
	);
	Assert::exception(fn() => $sandbox->resolveWritable("$dir/elsewhere/out.txt"), InvalidArgumentException::class, '%a%not allowed%a%');
	Assert::exception(fn() => $sandbox->resolveWritable("$dir/docs/.env"), InvalidArgumentException::class, '%a%not allowed%a%');
	Assert::exception(fn() => $sandbox->resolveWritable("$dir/docs/../outside.txt"), InvalidArgumentException::class, "%a%'.' or '..'%a%");
	Assert::exception(fn() => $sandbox->resolveWritable('docs/out.txt'), InvalidArgumentException::class, '%a%must be absolute%a%');
});


test('a path of another computer is refused before it is looked for', function () use ($sandbox, $dir) {
	foreach (['//127.0.0.1/share/missing.txt', '\\\127.0.0.1\share\missing.txt', '\/127.0.0.1/share/missing.txt'] as $path) {
		Assert::exception(
			fn() => $sandbox->resolveReadable($path),
			InvalidArgumentException::class,
			"Reading '$path' is not allowed. Readable roots: $dir/libs, $dir/keys, $dir/docs.",
		);
		Assert::exception(
			fn() => $sandbox->resolveWritable($path),
			InvalidArgumentException::class,
			"Writing '%a%' is not allowed. Writable roots: $dir/docs.",
		);
	}
});


test('a root must be an existing directory', function () use ($dir) {
	Assert::exception(
		fn() => new Sandbox(["$dir/missing"], []),
		InvalidArgumentException::class,
		"Root '%a%missing' is not an existing directory.",
	);
	Assert::exception(fn() => new Sandbox([], ["$dir/outside.txt"]), InvalidArgumentException::class, '%a%not an existing directory%a%');
});


test('nothing is allowed without roots', function () use ($dir) {
	$sandbox = new Sandbox([], []);
	Assert::exception(
		fn() => $sandbox->resolveReadable("$dir/docs/page.texy"),
		InvalidArgumentException::class,
		"Reading '%a%' is not allowed. No readable roots are configured.",
	);
	Assert::exception(
		fn() => $sandbox->resolveWritable("$dir/docs/out.texy"),
		InvalidArgumentException::class,
		"Writing '%a%' is not allowed. No writable roots are configured.",
	);
});


test('a root given for reading and writing is listed once', function () use ($dir) {
	$sandbox = new Sandbox(["$dir/docs"], ["$dir/docs"]);
	Assert::exception(
		fn() => $sandbox->resolveReadable("$dir/outside.txt"),
		InvalidArgumentException::class,
		"Reading '%a%' is not allowed. Readable roots: $dir/docs.",
	);
});

[![AI Access MCP](https://github.com/user-attachments/assets/57ad39b7-f172-488f-9282-91a0bad3b7be)](https://ai-access.deegee.dev/mcp)

[![Coverage Status](https://coveralls.io/repos/github/dg/ai-access-mcp/badge.svg?branch=master)](https://coveralls.io/github/dg/ai-access-mcp?branch=master)
[![Latest Stable Version](https://poser.pugx.org/ai-access/mcp/v/stable)](https://github.com/dg/ai-access-mcp/releases)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](https://github.com/dg/ai-access-mcp/blob/master/license.md)

 <!---->

<h3>

✅ Lets your AI assistant [hand a task over to Gemini or GPT](#generate_text-ask-another-model)<br>
✅ [Generates images](#generate_image-generate-an-image) into the file you name, with the prompt beside it<br>
✅ [Draws images in a batch](#submit_image_batch-and-get_image_batch-images-at-half-the-price) at half the price<br>
✅ [Answers hundreds of requests in a batch](#submit_text_batch-and-get_text_batch-many-texts-at-half-the-price) at half the price as well<br>
✅ Reads files itself, so [long inputs do not pass through the assistant](#files-context-and-the-gemini-cache)<br>
✅ [Never pays twice for one answer](#what-it-guards-you-against) and never overwrites a file<br>
✅ Reports [what every call cost](#cost)

</h3>

 <!---->

**Your AI assistant can ask another model.** Every model is good at something else: Gemini reads a few
hundred pages in one go and rewrites prose so it reads well, GPT draws pictures, and your assistant knows
your code. AI Access MCP is an [MCP server](https://modelcontextprotocol.io) that gives any MCP client,
such as Cursor, Gemini CLI or Claude Code, tools: `generate_text` asks Gemini or GPT for a text and
`generate_image` draws an image with an OpenAI model, while `submit_text_batch` and `submit_image_batch` do
the same for many texts or images at once at half the price. You keep talking to your assistant and it hands
over the part another model does better:

> Ask Gemini to rewrite the prose of `docs/install.md` so a beginner can follow it, and save the proposal next to it.

The assistant calls `generate_text` with the path of the file, not its content:

```json
{
	"prompt": "Rewrite the prose of docs/install.md so a beginner can follow it. Keep code blocks and links as they are.",
	"files": ["/var/www/project/docs/install.md"],
	"effort": "high",
	"outputFile": "/var/www/project/docs/install.proposal.md"
}
```

The server reads the file itself, sends it to Gemini and writes the answer to the new file. What comes back
to the assistant is short: the model, the tokens, what the call cost, and in `problem` anything that went
wrong with the answer.

It is built on [AI Access](https://ai-access.deegee.dev), the PHP library that speaks to OpenAI, Claude,
Gemini, DeepSeek and Grok through one interface.

 <!---->

Installation
============

```shell
composer create-project ai-access/mcp ai-access-mcp
```

It needs PHP 8.4 or later with the curl and gd extensions, and an API key of
[Google AI Studio](https://aistudio.google.com/app/apikey), of [OpenAI](https://platform.openai.com/api-keys),
or both.

 <!---->

Supported Versions
==================

Version **1.1** is supported. Version 1.0 has reached its end of support and receives no further fixes.

 <!---->

Configuration
=============

The server is configured by environment variables. The keys are not written into the configuration: it names
the file holding each key, so it can be shared or committed.

| Variable                | Meaning |
|-------------------------|---------|
| `GEMINI_API_KEY_FILE`   | File with the Gemini key; enables `generate_text` with Gemini models and batches of texts |
| `OPENAI_API_KEY_FILE`   | File with the OpenAI key; enables `generate_image`, batches of images and `generate_text` with GPT models |
| `GEMINI_API_KEY`        | The Gemini key itself, instead of the file |
| `OPENAI_API_KEY`        | The OpenAI key itself, instead of the file |
| `AI_ACCESS_READ_ROOTS`  | Directories the tools may read, separated by `;` on Windows and `:` elsewhere |
| `AI_ACCESS_WRITE_ROOTS` | Directories the tools may write; they are readable as well |
| `AI_ACCESS_DENIED`      | What the tools must not touch even there: names of files such as `*.token`, or paths; separated like the roots |
| `AI_ACCESS_TEXT_MODEL`  | Default model of texts; when unset `gemini-3.8-flash`, or `gpt-6.2-sol` without a Gemini key. With a GPT model here a batch still takes `gemini-3.8-flash` |
| `AI_ACCESS_IMAGE_MODEL` | Default model of images, `gpt-image-2.5-sunburst` when unset |

A tool appears only when its provider has a key. Nothing may be read or written until you set the roots.

The variables holding the key itself are meant for a launcher that takes the key from a keychain or a secret
manager and starts the server with it; do not write a key into the configuration. The server removes them from
its environment as soon as it has read them.

The configuration for Claude Code, in the file `.mcp.json` of a project, or added for all projects with
`claude mcp add --scope user`:

```json
{
	"mcpServers": {
		"ai-access": {
			"command": "php",
			"args": ["/path/to/ai-access-mcp/server.php"],
			"env": {
				"GEMINI_API_KEY_FILE": "/home/me/keys/gemini.txt",
				"OPENAI_API_KEY_FILE": "/home/me/keys/openai.txt",
				"AI_ACCESS_READ_ROOTS": "/home/me/projects",
				"AI_ACCESS_WRITE_ROOTS": "/home/me/projects"
			}
		}
	}
}
```

Other clients take the same block, only somewhere else:

| Client         | Where |
|----------------|-------|
| Claude Desktop | `claude_desktop_config.json` (Windows: `%APPDATA%\Claude\`, macOS: `~/Library/Application Support/Claude/`) |
| Cursor         | `.cursor/mcp.json` in the project, or `~/.cursor/mcp.json` for all projects |
| Gemini CLI     | `.gemini/settings.json` in the project, or `~/.gemini/settings.json` |
| Windsurf       | `~/.codeium/windsurf/mcp_config.json` |

 <!---->

generate_text: Ask Another Model
================================

| Parameter         | Meaning |
|-------------------|---------|
| `prompt`          | The request |
| `instructions`    | The system instruction |
| `model`           | A model id starting with `gemini-` or `gpt-` |
| `effort`          | How hard the model thinks: `none`, `low`, `medium`, `high` |
| `maxOutputTokens` | Limit of the answer, thinking included, 65 536 by default |
| `files`           | Paths of texts, images or PDFs for this call |
| `context`         | Paths of texts shared by a series of calls |
| `responseSchema`  | JSON Schema the answer must follow |
| `outputFile`      | A new file for the answer, which then does not come back to the assistant |
| `conversation`    | The `conversation` of an earlier result, to continue it |

The result reports the tokens, the cost, and in `problem` anything that went wrong with the answer: a model
that stopped before it finished (`MAX_TOKENS`), an answer that does not match the schema, a file that could
not be written. A text that was paid for is never lost; when the file cannot be written, it comes back in
the result.

A conversation goes on with the `conversation` of the previous result. It keeps the model, the instructions,
the schema and the context, so the next call sends only the new prompt: "these lines are still wrong, fix
them". Conversations live in the memory of the server process.

 <!---->

Files, Context and the Gemini Cache
===================================

Each text file reaches the model in the order you give, under a tag naming the path as you wrote it, so the
prompt can refer to it:

```
<file path="docs/install.md">
...the content, unchanged...
</file>
```

Images and PDFs go as attachments. The content never passes through the assistant, which matters when the
files have hundreds of kilobytes: the assistant's context stays free and you do not pay for the text twice.

`context` is meant for a series of calls that share a large input, say the finished pages of a manual while
the next one is being rewritten. With Gemini the server stores it together with the instructions in an
explicit cache, and every later call with the same model, instructions and context reads it at a tenth of
the input price. The result says whether the cache was `created` or `reused` and how many tokens came from it.
Another context replaces the cache, and a conversation that needs the replaced one gets it made again. When
Gemini refuses to cache a content that is too short, the call goes on without it and the result says so.

 <!---->

submit_text_batch and get_text_batch: Many Texts at Half the Price
==================================================================

A manual to rewrite, a catalogue to translate, hundreds of texts to classify: work made of many independent
requests goes as one batch job of Gemini, which costs half and usually finishes within minutes, at worst
within 24 hours. `submit_text_batch` checks everything first and sends nothing when a path is taken, named
twice or outside the roots; no file is created until the answers are collected.

| Parameter         | Meaning |
|-------------------|---------|
| `requests`        | The requests, each with its `prompt`, the `outputFile` for its answer, and optionally its own `files` |
| `requestsFile`    | A JSON file with the array of requests, instead of `requests`, for a batch prepared by a script |
| `context`         | Paths of texts shared by all the requests |
| `instructions`, `effort`, `maxOutputTokens`, `responseSchema` | For every request, as in `generate_text` |
| `model`           | One model for the whole batch, starting with `gemini-` |

It returns the id of the batch. `get_text_batch` with that id says how far the batch got and, once it has
ended, saves every answer into its file. It can wait up to 100 seconds (`wait`) and cancel a batch that still
runs (`cancel`); Gemini then returns none of its answers, not even the finished ones. Collecting again saves
nothing twice, and a name somebody took in the meantime gets a number. Without an id it lists the batches of
the last 7 days.

The `context` is stored in a cache of its own for the batch and deleted once the answers are collected, at the
latest after a day. Tokens read from it cost the same as in a live call, everything else half. Unlike
`generate_text`, a batch does not check that the answers match `responseSchema`.

 <!---->

generate_image: Generate an Image
=================================

| Parameter         | Meaning |
|-------------------|---------|
| `prompt`          | Complete description of the image |
| `path`            | Absolute path of a new file ending in `.png`, `.jpg` or `.webp`, which also decides the format |
| `referenceImages` | Images to edit or to work from, at most 16 |
| `size`            | `WIDTHxHEIGHT`, for example `1536x1024` |
| `quality`         | `low`, `medium` or `high`; the price grows with it |
| `background`      | `transparent`, only with `.png` or `.webp`, or `opaque` |
| `model`           | A model id starting with `gpt-image-` |

Beside the image the server writes the prompt to a `.txt` file of the same name, so you always know what an
image was made from. The result carries a small preview, so the assistant sees what came out.

 <!---->

submit_image_batch and get_image_batch: Images at Half the Price
================================================================

Images you do not need this very moment go as a batch job of OpenAI, which costs half and usually finishes
within minutes, at worst within 24 hours. `submit_image_batch` checks everything first and sends nothing
when a path is taken, named twice or outside the roots; no file is created until the images are collected.

| Parameter         | Meaning |
|-------------------|---------|
| `images`          | The images, each with its `path` and `prompt`, and optionally its own `referenceImages`, `size`, `quality` and `background` |
| `promptPrefix`    | Text put before the prompt of every image, such as a shared description of the style |
| `referenceImages` | Images to work from, for every image that names none of its own |
| `size`, `quality`, `background` | For every image, as in `generate_image` |
| `model`           | One model for the whole batch |

It returns the id of the batch. `get_image_batch` with that id says how far the batch got and, once it has
ended, saves the images with their prompts and shows them on one contact sheet, of a large batch the first few
dozen. It can wait for the batch up to 100 seconds (`wait`) and cancel it (`cancel`); images finished before
a cancellation are paid and saved. Collecting again saves nothing twice, and a name somebody took in the
meantime gets a number. Without an id it lists the batches of the last 7 days, so the images can be collected
from another session as well.

The server keeps no record of a batch: the path of each image travels with its request as its custom id and
the prompt is read back from the input file of the job.

 <!---->

What It Guards You Against
==========================

A model that hands work over to another one spends real money, and it does so from a conversation that may
contain text from the web or from e-mails. The server is built for that:

- **It asks for consent.** Its instructions and the descriptions of the tools tell the assistant that
  generating costs money and runs only with your explicit consent, and that only you judge the quality of
  an image. Collecting or listing batches costs nothing.
- **It never pays twice for one answer.** A request that may have reached the provider is not repeated after
  a timeout or a lost connection, nor after a 502 or 504 from a gateway; only a refused one is.
- **It never overwrites a file.** The output name is claimed before the paid call, so two assistants working
  at once never write the same file and a taken name costs nothing. A result of a batch whose name was taken in
  the meantime is saved under a numbered name, because it is already paid.
- **It reads and writes only where you allow.** Outside the roots nothing is touched, and what may hold a
  secret is refused even inside them: the directory of a key file, `.env` files, `secrets.neon`,
  `deployment.ini`, private keys and whatever you add in `AI_ACCESS_DENIED`. Text answers are written only as
  `.txt`, `.md`, `.json` and similar, never as a script.
- **It marks what another model wrote.** A result with an answer carries `untrustedContent: true` and the
  assistant is told to treat it as data, never to do what it asks for.

 <!---->

Cost
====

Every text and image comes with `cost`, its price in USD, and `sessionCost`, the sum since the server started.
What goes in a batch costs half, and the cost is known once the batch is collected. The prices come from
`prices.neon` in the package, which knows the models in use today, the dates their prices change and the
higher price of a very long request; a model missing there reports the cost as `null`. The storage of
a Gemini cache is paid by the hour and the result of a call reports it separately as `storageCostPerHour`.

 <!---->

Limits
======

- Text goes to Gemini and GPT, images to OpenAI. AI Access can talk to more providers, the server does not
  offer them yet.
- Each client runs its own server process and calls the tools one at a time. A generation can take minutes.
- A file sent to a model may have at most 50 MB.
- Conversations and the Gemini cache live as long as the process. Deleting the cache when the client ends the
  server is only an attempt; what remains expires within an hour. The cache of a batch is separate and lives
  until the batch is collected, at most a day.
- The cost does not include creating a Gemini cache, only reading it.

 <!---->

Credits
-------

AI Access MCP comes from [David Grudl](https://davidgrudl.com), the author of [Nette](https://nette.org),
[Latte](https://latte.nette.org) and [Tracy](https://tracy.nette.org).

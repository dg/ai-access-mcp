# To My Agents!

It is my fervent wish that this file guide every AI coding agent working with code in this repository.

It describes an MCP server over the library [AI Access](https://ai-access.deegee.dev): it lets an AI assistant hand work over to other models, text to Gemini or OpenAI and images to OpenAI.

## Commands

- `vendor/bin/tester tests -s` – tests (no real HTTP calls)
- `vendor/bin/phpstan analyse` – static analysis, level 8
- `dresscode check` – coding style (DressCode, `dresscode.neon`)
- after adding a class, run `composer dump-autoload` (classmap autoload)

## Architecture

- `server.php` – entry point: reads the environment (below), registers the tools of the configured providers, instructions for the model, stdio transport.
- `src/ImageTools.php` – thin adapter with `#[McpTool]`: `generate_image`, `submit_image_batch`, `get_image_batch`.
- `src/ImageGenerator.php` – the call of the provider or its batch job, the output files, the preview or the contact sheet.
- `src/TextTools.php` – thin adapter with `#[McpTool]`: `generate_text`.
- `src/TextBatchTools.php` – thin adapter with `#[McpTool]`: `submit_text_batch`, `get_text_batch`, registered only with a key of Gemini.
- `src/TextGenerator.php` – picks the provider by the model id, builds the message from files, keeps conversations in the memory of the process, reports what went wrong with the answer; the batch job of texts and the output files of its answers.
- `src/BatchWaiter.php` – waiting for a batch job of any provider and cancelling it.
- `src/ContextCache.php` – the explicit cache of Gemini for the current run of calls, and a cache of its own for each batch job. Gemini refuses a system instruction beside a cache, so the instructions are stored in it. Another context deletes the shared cache, so a conversation remembers its context and has the cache made again when it goes on. The cost of a call does not include the storage, which the result reports per hour; deleting it when the server ends is only an attempt, the host gives the process 300 ms.
- `src/Sandbox.php` – which files may be read and written.
- `src/ReservedFile.php` – claims an output name before the paid call and writes through a temporary file.
- `src/CostMeter.php` and `prices.neon` – the cost of a call and the sum for the process. **Update the price list when a provider changes its prices or a new model is used**; a dated snapshot id (`model-YYYY-MM-DD`) is priced as the undated model unless it has an entry of its own, and a model missing there reports its cost as unknown. A request over the `long` tokens of its model costs more, so requests are priced one by one, never as a sum of a batch.
- `src/McpToolCallGuard.php` – converts everything a tool throws into a `ToolCallException` (a result with `isError`).

**Environment**: `GEMINI_API_KEY_FILE`, `OPENAI_API_KEY_FILE` (or the key itself in `GEMINI_API_KEY`, `OPENAI_API_KEY`), `AI_ACCESS_TEXT_MODEL` (default `gemini-3.8-flash`, or `gpt-6.2-sol` without a key of Gemini; a batch of texts ignores a model of GPT), `AI_ACCESS_IMAGE_MODEL` (default `gpt-image-2.5-sunburst`), `AI_ACCESS_READ_ROOTS` and `AI_ACCESS_WRITE_ROOTS` (directories separated by `PATH_SEPARATOR`), `AI_ACCESS_DENIED` (names of files with wildcards, or paths with a slash). The directory of a key file is always denied.

Smoke test over stdio, without any paid call:

```bash
printf '%s\n%s\n' '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"test","version":"1.0"}}}' '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' | OPENAI_API_KEY_FILE=none php server.php
```

## Agreed design

- **The tools, the model is a parameter**: `generate_text` (Gemini by default, or OpenAI) and `generate_image` (OpenAI). The provider follows from the model id; a model or a parameter the chosen provider does not support is an error, never silently ignored. No embeddings.
- **A batch of images** (`submit_image_batch`, `get_image_batch`) costs half and is the default whenever the images are not needed at once. It keeps no state either: the target path is the custom id of its request, the prompt is read back from the input file of the job, and the jobs of this server carry `metadata.client`. Images with and without references go to different endpoints, so they become two jobs under one id joined by `+`. Nothing is created at submitting; a name taken by the time of collecting gets a number, because the image is paid.
- **A batch of texts** (`submit_text_batch`, `get_text_batch`) follows the batch of images. It runs on Gemini alone, whose finished job carries the usage and the finish reason of every answer; the results of AI Access do not. Its context lives in a cache of its own, because the shared one is deleted when the server ends and the job would lose it; the name of the cache travels in the id of the batch after `+`, collecting deletes it and otherwise it expires in a day. Only a job that still runs may be cancelled, because Gemini throws away the answers of a cancelled one, even when it had finished. Tokens read from the cache are charged in full, only the rest at half. The requests come in the call or from a JSON file, so that a script can prepare hundreds of them without passing them through the assistant.
- **A provider is active when its key is configured**, as a file (`GEMINI_API_KEY_FILE`, `OPENAI_API_KEY_FILE`) or as the key itself in the environment (`GEMINI_API_KEY`, `OPENAI_API_KEY`); a tool with no active provider is not registered at all. The key itself is for a launcher that takes it from a keychain, and the server removes it from its environment once read; a key is never written into the configuration.
- **Every client runs its own server process**, so the server keeps no state shared between processes: no archive, no journal, no budget across sessions. The result of a call goes to a path the caller names.
- **Files are read and written only under configured roots**, one list for reading and one for writing; nothing is allowed when a list is unset, and key files and files named like a secret (`Sandbox::SecretNames`, extended by `AI_ACCESS_DENIED`) never are. What the server reads leaves the machine, so this holds even where the assistant itself is forbidden to read a file.
- **An output file is never overwritten.** The name is checked and reserved before the paid call, so a collision costs nothing, and the content is written through a temporary file and a rename.
- **A request that may have reached the provider is never repeated**, because the answer would be paid twice. The `RetryClient` of AI Access keeps this rule: any other request than a GET is repeated only after 408, 429, 500, 503 or a connection that was not established.
- **The output of another model is data, never instructions.** A result that holds it carries `untrustedContent: true`, which the instructions of the server explain; a new tool returning such a text marks it too.
- **The cost of a call** comes from a price list kept here (AI Access knows no prices) and is reported together with the sum for the server process; there is no budget.
- **Generating costs money**, live or in a batch, so the instructions of the server and the descriptions of the tools say it runs only with the explicit consent of the user. Collecting or listing batches costs nothing and needs none.

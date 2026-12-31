# Backlit v0.2.0 release notes

## The headline: a pure-Go engine, and pages no longer 500 under page caching

Two releases in one, really: the lit-ssr binary underneath Backlit made its pure-Go engine the default, and a caching bug that could take down every cached node page got found and fixed by a real end-to-end test.

## Critical fix: cache metadata corruption (500s on cached pages)

`hook_entity_view_alter` applied the `backlit.settings` config cacheability with `CacheableMetadata::applyTo()`, which **replaces** the render array's `#cache` entries rather than merging them. Every node build lost the cache contexts accumulated by other hooks and render elements. The corrupted entries then failed Drupal's page-level variation cache consistency check:

```
LogicException: The complete set of cache contexts for a variation cache
item must contain all of the initial cache contexts
```

Any Drupal page with page caching enabled that rendered a node returned a 500. PHPUnit never caught it because the test suites render without page-level variation caches; a podman-based end-to-end test (clean Drupal 11, official image, anonymous HTTP request) reproduced it, bisected it, and confirmed the fix. The merge is now pinned by regression tests asserting that pre-existing cache contexts survive and the `config:backlit.settings` tag lands in every render mode.

## lit-ssr v0.6.0: pure-Go engine by default

Backlit's download script now defaults to lit-ssr v0.6.0:

- The rendering engine is [fastschema/qjs](https://github.com/fastschema/qjs) (QuickJS-ng): pure Go, no CGo, no WASM artifacts, no Javy toolchain. If your server running so hot that adding a new moving part terrifies you: there is no new part. One static binary, now with even less inside it.
- Worker startup is roughly 3x faster (about 205ms on a 2-vCPU host)
- Components may use top-level await; a component whose top-level await never settles times out with a clear error after 30 seconds instead of hanging startup
- The Javy WASM engine remains available (`--engine=javy`) and output is byte-identical across engines
- The NUL-delimited stdin/stdout protocol is unchanged; PHP and Drupal integrations need no changes

## New: minify shadow roots

Set `minify: true` on the Backlit settings page (or `$config['backlit.settings']['minify'] = TRUE`) to strip CSS comments from `<style>` blocks and non-Lit HTML comments from inside shadow roots. Lit hydration markers are always preserved, and content outside shadow roots is never touched. Character-level scanning, no regular expressions. Off by default.

## Also in this release

- `--skip-bundle` mode: pass a pre-built JS bundle via `$settings['backlit']['bundle']` and skip esbuild entirely (useful for hosts without Node.js)
- #post_render render mode: attach SSR output to the render array so it is cached with the page, alongside the original response-subscriber mode
- Benchmarks directory for measuring render throughput
- CI: Composer's security-advisory blocking (which currently rejects every masterminds/html5 release and makes Drupal 11.x unresolvable) is disabled for the throwaway CI project with an explanatory comment
- README: engine section, minify docs, and performance numbers updated for v0.6.0

## Upgrade notes

- **The 500 fix is automatic.** If you saw the variation-cache LogicException on cached pages, this release resolves it.
- Existing `components_dir` workflows are unchanged. The binary version can be pinned per environment by passing a version argument to `scripts/download-binary.sh`.
- Drupal 10 and 11, PHP 8.1 through 8.3, all tested in CI.

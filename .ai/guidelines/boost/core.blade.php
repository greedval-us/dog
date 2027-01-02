Prefer Boost MCP. Use `search-docs` before Laravel API, configuration or version-specific changes. Reuse sufficient results. Skip for copy-only edits. Filter by package separately from search terms. Use several broad queries for alternatives, multiple words for AND and quotes for exact phrases. Use `get-absolute-url` before sharing URLs and check recent `browser-logs` for UI errors.

@scoped(['**/*.php'])
# Laravel tools

Use `database-schema` before model or migration work and `database-query` for read-only queries. Prefer Artisan commands over Tinker. Check `php artisan list`, command help, `route:list` and `config:show`. Prefer tests with factories. Never create models in Tinker without approval. Single-quote the shell argument to `php artisan tinker --execute` to avoid expansion and use double quotes for PHP strings inside it.
@endscoped

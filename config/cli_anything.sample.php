<?php
/**
 * CLI-Anything configuration
 *
 * Copy this file to `config/cli_anything.php` and adjust it.
 * Every value can also be provided through the environment, which is the
 * recommended way for containers:
 *
 *   SLIMS_CLI_ANYTHING_TOKEN
 *   SLIMS_CLI_ANYTHING_ALLOW_WRITE
 *   SLIMS_CLI_ANYTHING_ALLOW_BULK
 *   SLIMS_CLI_ANYTHING_BACKUP_DIR
 *   SLIMS_CLI_ANYTHING_USER_ID
 *   SLIMS_CLI_ANYTHING_RATE_FILE
 *   SLIMS_CLI_ANYTHING_DEBUG
 *
 * Generate a token with:  php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
 */

return [
    /**
     * Master switch for the HTTP bridge plugin
     * (`plugins/cli_anything/cli_anything.plugin.php`).
     *
     * The `tarsius` commands do not depend on this flag; they always work
     * for whoever can already run PHP on the server.
     */
    'enabled' => true,

    /**
     * Shared secret for the HTTP bridge. An empty token disables the bridge
     * completely (no routes are registered, no endpoint answers).
     *
     * Send it as `X-CLI-Anything-Token: <token>` (or `Authorization: Bearer`).
     * Never put the token in a URL that ends up in a log or a browser
     * history: prefer the header.
     */
    'token' => '',

    /**
     * Staff account recorded in `system_log` for every write. Point this at
     * a dedicated account so agent activity is easy to filter.
     */
    'user_id' => 1,
    'user_name' => 'CLI-Anything',

    /**
     * Write gate. While false, `--commit` and POST writes fail with
     * WRITE_DISABLED and the dry run still works.
     */
    'allow_write' => false,

    /**
     * Bulk gate. Any call that would touch more than one record (for
     * example a multi-item checkout) also requires this flag, and triggers
     * a database dump before writing.
     */
    'allow_bulk' => false,

    /**
     * Mask patron e-mail, phone, fax and address in every payload.
     * Keep this on for anything that feeds an LLM.
     */
    'redact_pii' => true,

    /**
     * Allow HTTP clients to bypass the masking with `?reveal=1`.
     * Leave this off unless you really need it.
     */
    'allow_pii_reveal' => false,

    /**
     * Where automatic pre-write backups are stored.
     * Empty string = <slims>/files/backup/
     */
    'backup_dir' => '',

    /**
     * Default page size for list endpoints (hard cap: 100).
     */
    'default_limit' => 20,

    /**
     * Where the HTTP bridge keeps its per-caller request counters.
     *
     * One JSON file, `flock`-protected, pruned on every write. Empty string
     * = <slims>/files/chatbot/cli-anything-rate.json, which is already
     * protected by the chatbot's deny-all .htaccess. Point it outside the
     * web root if you prefer; the directory must be writable by PHP.
     */
    'rate_file' => '',

    /**
     * Include internal error messages and SQL context in HTTP error
     * envelopes. Off by default: `Query::getError()` carries table names and
     * fragments. Turn it on only while debugging a staging copy.
     */
    'debug' => false,
    /**
     * Catalogue search: ranking weights and typo tolerance.
     *
     * The same block is read by `biblioList()` for the console and the HTTP
     * bridge; the chatbot passes its own copy from config/chatbot.php. Partial
     * blocks are fine -- anything missing keeps the built-in value.
     *
     * `fulltext` is only used when the schema already has a FULLTEXT index on
     * biblio.title. Nothing here runs ALTER TABLE.
     */
    'search' => [
        'sort' => 'relevance',
        'typo' => true,
        'suggestions' => 5,
        'min_similarity' => 0.55,
        'max_tokens' => 6,
        'stopwords' => [],
        'fulltext' => true,
        'weights' => [
            'title_exact' => 120,
            'isbn_exact' => 110,
            'title_prefix' => 70,
            'title_contains' => 45,
            'call_number' => 40,
            'author' => 30,
            'subject' => 25,
            'publisher' => 15,
            'fulltext' => 35,
        ],
    ],
];

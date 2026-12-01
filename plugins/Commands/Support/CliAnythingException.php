<?php
/**
 * CLI-Anything for SLiMS 9 Bulian
 *
 * Machine readable error object shared by the tarsius commands
 * (`plugins/Commands/CliAnything*.php`) and the HTTP bridge
 * (`plugins/cli_anything/cli_anything.plugin.php`).
 *
 * @license GPLv3
 */

namespace Commands\Support;

class CliAnythingException extends \Exception
{
    /**
     * Stable error code consumed by the Python harness.
     *
     * @var string
     */
    protected string $errorCode = 'GENERAL_ERROR';

    /**
     * Extra payload describing the failure.
     *
     * @var array
     */
    protected array $context = [];

    public function __construct(string $errorCode, string $message, array $context = [])
    {
        $this->errorCode = $errorCode;
        $this->context = $context;

        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function context(): array
    {
        return $this->context;
    }

    /**
     * Envelope used by every CLI-Anything entry point.
     *
     * `$reveal` exists because the same exception reaches two very different
     * audiences. A terminal operator already has the database and the code,
     * so the full text helps. An HTTP caller may be anyone holding a token,
     * and a failing query names tables, columns and sometimes the values the
     * caller sent: `lib/Query.php` stores `PDOException::getMessage()` and
     * `rows()` wraps it verbatim into `QUERY_FAILED`.
     *
     * @param bool $reveal false for any response that leaves the server
     * @return array
     */
    public function toArray(bool $reveal = true): array
    {
        return [
            'ok' => false,
            'schema' => CliAnything::SCHEMA_VERSION,
            'error' => [
                'code' => $this->errorCode,
                'message' => $reveal ? $this->getMessage() : self::generic($this->errorCode),
                'context' => $reveal ? $this->context : [],
            ],
        ];
    }

    /**
     * A sentence that is true for this code without describing internals.
     *
     * @param string $code
     * @return string
     */
    public static function generic(string $code): string
    {
        $map = [
            'UNAUTHORIZED' => 'A valid token is required.',
            'BRIDGE_NOT_CONFIGURED' => 'The bridge is not configured yet.',
            'WRITE_DISABLED' => 'Writing is disabled on this installation.',
            'BULK_DISABLED' => 'Bulk operations are disabled on this installation.',
            'PII_REVEAL_DISABLED' => 'Revealing patron data is disabled on this installation.',
            'METHOD_NOT_ALLOWED' => 'This endpoint only accepts POST.',
            'INVALID_ARGUMENT' => 'One of the parameters is missing or invalid.',
            'UNKNOWN_ENDPOINT' => 'Unknown endpoint.',
            'BIBLIO_NOT_FOUND' => 'Bibliography not found.',
            'ITEM_NOT_FOUND' => 'Item not found.',
            'MEMBER_NOT_FOUND' => 'Member not found.',
            'LOAN_NOT_FOUND' => 'Loan not found.',
            'MEMBER_EXPIRED' => 'The membership has expired.',
            'MEMBER_PENDING' => 'The membership is not active yet.',
            'LOAN_REJECTED' => 'The circulation rule refused this request.',
            'ITEM_RESERVED' => 'The item is reserved for another member.',
            'RENEW_LIMIT_REACHED' => 'The renewal limit has been reached.',
            'TRANSACTION_FAILED' => 'The transaction did not complete.',
            'BACKUP_FAILED' => 'The backup did not complete, so nothing was written.',
            'QUERY_FAILED' => 'The database query failed. The detail is in the server log.',
        ];

        return $map[$code] ?? 'The request could not be completed.';
    }
}

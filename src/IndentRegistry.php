<?php

declare(strict_types=1);

namespace RepinsPL\PhpCsFixerHtmlIndent;

/**
 * Static registry for sharing per-block indent values between DedentFixer and
 * ReindentFixer.
 *
 * Both fixers iterate T_OPEN_TAG tokens in reverse order. Dedent (priority 1000)
 * stores one entry per multi-line block; Reindent (priority -1000) retrieves them in
 * the same reverse order. This allows Dedent to strip trailing tabs from T_INLINE_HTML
 * (preventing interference from fixers like statement_indentation) while Reindent
 * can still restore the original indentation.
 *
 * An entry is stored for every multi-line block, whether or not dedent moved it.
 * 'dedented' says which it was. For a block dedent left alone, 'lines' carries the
 * indentation of every line it owned before any fixer ran, which is what reindent
 * needs to undo a shift leaked into it by an earlier dedented block.
 */
final class IndentRegistry
{
	/**
	 * @var array<int, list<array{base: null|string, code: string, depth: int, lines: list<string>, dedented: bool}>>
	 *      Keyed by spl_object_id of Tokens
	 */
	private static array $pendingIndents = [];

	/**
	 * @param list<string> $lineIndents
	 */
	public static function push(
		int $tokensId,
		?string $baseIndent,
		?string $codeIndent = null,
		int $closingDepth = 0,
		array $lineIndents = [],
		bool $dedented = false,
	): void {
		self::$pendingIndents[$tokensId][] = [
			'base' => $baseIndent,
			'code' => $codeIndent ?? $baseIndent ?? '',
			'depth' => $closingDepth,
			'lines' => $lineIndents,
			'dedented' => $dedented,
		];
	}

	/**
	 * @return null|array{base: null|string, code: string, depth: int, lines: list<string>, dedented: bool}
	 */
	public static function shift(int $tokensId): ?array
	{
		if (empty(self::$pendingIndents[$tokensId])) {
			return null;
		}

		return array_shift(self::$pendingIndents[$tokensId]);
	}

	/**
	 * Tells whether any not-yet-shifted entry belongs to a block dedent actually
	 * moved. Entries are shifted in reverse file order, so the pending ones belong
	 * to blocks earlier in the file than the block currently processed by the
	 * reindent fixer.
	 */
	public static function hasPendingDedented(int $tokensId): bool
	{
		foreach (self::$pendingIndents[$tokensId] ?? [] as $entry) {
			if ($entry['dedented']) {
				return true;
			}
		}

		return false;
	}

	public static function clear(int $tokensId): void
	{
		unset(self::$pendingIndents[$tokensId]);
	}
}

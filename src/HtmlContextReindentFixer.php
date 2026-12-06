<?php

declare(strict_types=1);

namespace RepinsPL\PhpCsFixerHtmlIndent;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;

final class HtmlContextReindentFixer extends AbstractFixer
{
	use HtmlContextDetectionTrait;

	public function getName(): string
	{
		return 'RepinsPL/html_context_reindent';
	}

	public function getDefinition(): FixerDefinitionInterface
	{
		return new FixerDefinition(
			'Restores base HTML-context indentation to PHP blocks after other fixers have processed them.',
			[],
		);
	}

	public function isCandidate(Tokens $tokens): bool
	{
		return $tokens->isTokenKindFound(T_CLOSE_TAG);
	}

	public function getPriority(): int
	{
		return -1000;
	}

	protected function applyFix(\SplFileInfo $file, Tokens $tokens): void
	{
		for ($index = $tokens->count() - 1; $index >= 0; --$index) {
			if (!$tokens[$index]->isGivenKind(T_OPEN_TAG)) {
				continue;
			}

			if (!str_ends_with($tokens[$index]->getContent(), "\n")) {
				continue;
			}

			$registryEntry = IndentRegistry::shift(spl_object_id($tokens));

			if ($registryEntry !== null) {
				$baseIndent = $registryEntry['base'];
				$codeIndent = $baseIndent === null ? null : $registryEntry['code'];
				$dedented = $registryEntry['dedented'];
				$lineIndents = $registryEntry['lines'];
			} else {
				// Fallback: detect from T_INLINE_HTML (for cases without dedent).
				// Nothing was recorded, so there is no snapshot to restore from.
				$baseIndent = $this->detectBaseIndent($tokens, $index);
				$codeIndent = null;
				$dedented = $baseIndent !== null;
				$lineIndents = [];
			}

			if (!$dedented) {
				// Dedent left this block alone: no HTML base indent, a close tag
				// outside the scope its open tag lives in, or braces still
				// unbalanced at that close tag. It has to come out of the run
				// exactly as it went in, which it does not do by itself once an
				// earlier block has been dedented.
				$this->restoreUntouchedBlock($tokens, $index, $lineIndents);
				continue;
			}

			$closeIndex = $this->findBlockClose($tokens, $index);
			if ($closeIndex === null) {
				continue;
			}

			$this->restoreInlineHtmlIndent($tokens, $index, $baseIndent);

			$codeIndent ??= $baseIndent . $this->detectIndentUnit($tokens, $index, $closeIndex);
			$this->reindentBlock($tokens, $index, $closeIndex, $codeIndent, $baseIndent);
		}
	}

	/**
	 * Puts a block dedent left alone back at the indentation it had before the run.
	 *
	 * Such a block is not formatted by this pair at all, and left to itself it comes
	 * out of the formatter unchanged. It stops doing so once an earlier block in the
	 * file has been dedented to column 0: statement_indentation then records an empty
	 * "previous line indent" and re-indents what follows in the same scope, this
	 * block included. The shift it applies is not uniform, as one line of a block can
	 * gain a level while another drops to column 0, so the only thing that reliably
	 * describes the block is what it looked like beforehand, which dedent recorded
	 * line by line.
	 *
	 * The snapshot is applied only when the line count still matches: another fixer
	 * may legitimately have added or removed a line inside the block, and undoing
	 * that is not this fixer's business.
	 *
	 * @param list<string> $lineIndents
	 */
	private function restoreUntouchedBlock(Tokens $tokens, int $openIndex, array $lineIndents): void
	{
		if ($lineIndents === [] || !IndentRegistry::hasPendingDedented(spl_object_id($tokens))) {
			return;
		}

		$current = $this->blockLineIndents($tokens, $openIndex);
		if ($current === $lineIndents || count($current) !== count($lineIndents)) {
			return;
		}

		$position = 0;
		$firstIndex = $openIndex + 1;
		$startIndex = $firstIndex;

		if ($firstIndex >= $tokens->count() || !$tokens[$firstIndex]->isGivenKind(T_WHITESPACE)) {
			// The first token sits right after the open tag's newline, so the
			// recorded indent of that line has no token of its own to live in.
			if ($lineIndents[0] !== '') {
				$tokens->insertAt($firstIndex, new Token([T_WHITESPACE, $lineIndents[0]]));
				++$startIndex;
			}

			$position = 1;
		}

		$count = $tokens->count();

		for ($i = $startIndex; $i < $count; ++$i) {
			if ($tokens[$i]->isGivenKind(T_CLOSE_TAG)) {
				break;
			}

			if (!$tokens[$i]->isGivenKind(T_WHITESPACE)) {
				continue;
			}

			$content = $tokens[$i]->getContent();
			$newContent = $this->rewriteLineIndents(
				$content,
				$i === $firstIndex && $position === 0,
				$lineIndents,
				$position,
			);

			if ($newContent === $content) {
				continue;
			}

			if ($newContent === '') {
				// A token holding nothing but the lead indent, recorded as empty:
				// an id-based Token cannot carry an empty string, so drop it.
				$tokens->clearAt($i);

				continue;
			}

			$tokens[$i] = new Token([T_WHITESPACE, $newContent]);
		}
	}

	/**
	 * Rewrites the indentation one whitespace token carries, taking an entry from
	 * $lineIndents per line it starts and advancing $position. $isLead marks the
	 * token right after T_OPEN_TAG, whose first line begins at the token's start
	 * rather than after a newline of its own. Only indentation is touched; spacing
	 * inside a line belongs to other fixers.
	 *
	 * @param list<string> $lineIndents
	 */
	private function rewriteLineIndents(string $content, bool $isLead, array $lineIndents, int &$position): string
	{
		$head = '';

		if ($isLead) {
			$newlineIndex = strpos($content, "\n");
			$head = $lineIndents[$position++];
			$content = $newlineIndex === false ? '' : substr($content, $newlineIndex);
		}

		// Not an arrow function: those capture by value, so $position would never
		// advance and every line past the first would take the same entry.
		return $head . preg_replace_callback(
			'/\n[ \t]*/',
			static function () use ($lineIndents, &$position): string {
				return "\n" . $lineIndents[$position++];
			},
			$content,
		);
	}

	/**
	 * Tells whether the token at $index opens an alternative-syntax block, i.e. its
	 * condition is followed by ':' rather than by a brace.
	 */
	private function opensAlternativeSyntaxBlock(Tokens $tokens, int $index): bool
	{
		$parenIndex = $tokens->getNextMeaningfulToken($index);
		if ($parenIndex === null || !$tokens[$parenIndex]->equals('(')) {
			return false;
		}

		$parenCloseIndex = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_PARENTHESIS_BRACE, $parenIndex);
		$afterParenIndex = $tokens->getNextMeaningfulToken($parenCloseIndex);

		return $afterParenIndex !== null && $tokens[$afterParenIndex]->equals(':');
	}

	/**
	 * Detects the base indentation the formatter (e.g. statement_indentation) applied
	 * to the whole block. When the block sits inside an outer control structure split
	 * across an HTML island, every line is shifted right by this amount; it must be
	 * stripped before re-applying codeIndent so sibling statements line up with the
	 * first one. The first statement is excluded on purpose: it sits in a statement
	 * scope of its own, whose shift reindentBlock() measures separately via
	 * detectLeadIndent(), regardless of how many lines that first statement spans, so
	 * the scan starts past $firstStatementEnd (see firstStatementEndIndex()).
	 */
	private function detectFormatterBaseIndent(Tokens $tokens, int $firstStatementEnd, int $closeIndex): string
	{
		$min = null;

		// Starts past the entire first statement, not just its first token: that
		// statement is handled separately in reindentBlock() and, per the docblock
		// above, statement_indentation usually leaves all of it at column 0 regardless
		// of real brace depth, even a multi-line one (e.g. a call with an array
		// argument). Including its later lines here would pull $min down to ''
		// whenever the block sits inside control structures still open from
		// outside it, hiding the real depth this method exists to detect.
		//
		// Stops one token short of the close tag for the same reason: that last
		// whitespace token holds no statement line, reindentBlock() aligns it with
		// baseIndent on its own, and the formatter does sometimes leave it at column 0
		// (e.g. when the preceding block has no body), which would again pull $min
		// down to '' and leave the real shift in place.
		for ($i = $firstStatementEnd + 1; $i < $closeIndex - 1; ++$i) {
			if (!$tokens[$i]->isGivenKind(T_WHITESPACE)) {
				continue;
			}

			// Indentation after each newline that precedes real content (skip blank lines).
			if (preg_match_all('/\n([ \t]*)(?=[^\n \t]|$)/', $tokens[$i]->getContent(), $matches)) {
				foreach ($matches[1] as $indent) {
					if ($min === null || strlen($indent) < strlen($min)) {
						$min = $indent;
					}
				}
			}
		}

		return $min ?? '';
	}

	/**
	 * Finds the index of the token that ends the first statement after
	 * $openIndex: the first top-level ';' or the closing '}' of a first
	 * statement that is itself a brace block (e.g. `if (...) { ... }` with no
	 * trailing semicolon). Bracket/paren/brace depth is tracked so a ';' or '}'
	 * belonging to a nested array, call, or block (e.g. inside the array
	 * argument of a call) isn't mistaken for the end of the statement.
	 *
	 * Alternative-syntax blocks (`if (...): ... endif;`) open no brace, so they
	 * are counted as their own depth level; otherwise the ';' of the first
	 * statement in their body would end the scan.
	 */
	private function firstStatementEndIndex(Tokens $tokens, int $openIndex, int $closeIndex): int
	{
		$depth = 0;

		for ($i = $openIndex + 1; $i < $closeIndex; ++$i) {
			$token = $tokens[$i];

			if ($token->equals('(') || $token->equals('[') || $token->equals('{')) {
				++$depth;
			} elseif ($token->equals(')') || $token->equals(']')) {
				--$depth;
			} elseif ($token->isGivenKind([T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE])) {
				--$depth;
			} elseif (
				// T_ELSEIF is absent on purpose: `elseif (...):` continues the block
				// opened by `if (...):` and shares its `endif`.
				$token->isGivenKind([T_IF, T_FOR, T_FOREACH, T_WHILE, T_SWITCH, T_DECLARE])
				&& $this->opensAlternativeSyntaxBlock($tokens, $i)
			) {
				++$depth;
			} elseif ($token->equals('}')) {
				--$depth;
				if ($depth === 0 && !$this->continuesStatement($tokens, $i)) {
					return $i;
				}
			} elseif ($depth === 0 && $token->equals(';')) {
				return $i;
			}
		}

		return $closeIndex;
	}

	/**
	 * Tells whether the '}' at $index is followed by a keyword that carries the
	 * same statement on instead of starting a new one. statement_indentation keeps
	 * the whole `if`/`else`, `try`/`catch` or `do`/`while` construct in a single
	 * statement scope, so its closing braces are not statement boundaries.
	 */
	private function continuesStatement(Tokens $tokens, int $index): bool
	{
		$nextIndex = $tokens->getNextMeaningfulToken($index);
		if ($nextIndex === null) {
			return false;
		}

		if ($tokens[$nextIndex]->isGivenKind([T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY])) {
			return true;
		}

		if (!$tokens[$nextIndex]->isGivenKind(T_WHILE)) {
			return false;
		}

		// Only the `while` of a do-while continues the statement; a `while` loop
		// that merely follows an unrelated block starts a new one.
		$openBraceIndex = $tokens->findBlockStart(Tokens::BLOCK_TYPE_CURLY_BRACE, $index);
		$beforeBraceIndex = $tokens->getPrevMeaningfulToken($openBraceIndex);

		return $beforeBraceIndex !== null && $tokens[$beforeBraceIndex]->isGivenKind(T_DO);
	}

	private function detectIndentUnit(Tokens $tokens, int $openIndex, int $closeIndex): string
	{
		$minIndent = null;

		for ($i = $openIndex + 1; $i < $closeIndex; ++$i) {
			if (!$tokens[$i]->isGivenKind(T_WHITESPACE)) {
				continue;
			}

			$content = $tokens[$i]->getContent();
			if (preg_match_all('/\n(\t+| +)/', $content, $matches)) {
				foreach ($matches[1] as $indent) {
					if ($minIndent === null || strlen($indent) < strlen($minIndent)) {
						$minIndent = $indent;
					}
				}
			}
		}

		return $minIndent ?? '    ';
	}

	private function restoreInlineHtmlIndent(Tokens $tokens, int $openTagIndex, string $baseIndent): void
	{
		$prevIndex = $openTagIndex - 1;
		if ($prevIndex < 0 || !$tokens[$prevIndex]->isGivenKind(T_INLINE_HTML)) {
			return;
		}

		$content = $tokens[$prevIndex]->getContent();
		$tokens[$prevIndex] = new Token([T_INLINE_HTML, $content . $baseIndent]);
	}

	private function reindentBlock(Tokens $tokens, int $openIndex, int $closeIndex, string $codeIndent, string $baseIndent): void
	{
		// Base indent the formatter (e.g. statement_indentation) gave statements after
		// the first one. When the block sits inside an outer control structure split
		// across an HTML island, those lines are shifted right by this amount; strip
		// it before adding codeIndent so sibling statements line up with the first.
		// The first statement (see firstStatementEndIndex()) lives in a statement scope
		// of its own and carries a shift of its own, so it is measured separately:
		// normally none at all (statement_indentation leaves it at relative zero,
		// however many lines it spans), but a shift leaked in by an earlier dedented
		// block moves that statement too, and shows up on its very first line.
		//
		// That first line is the only reliable measure: the continuation lines of a
		// multi-line first statement carry legitimate relative indent on top of the
		// shift (e.g. a fluent chain, where every one of them is deeper), so a minimum
		// taken over them would strip a level the code is entitled to.
		$firstStatementEnd = $this->firstStatementEndIndex($tokens, $openIndex, $closeIndex);
		$formatterBase = $this->detectFormatterBaseIndent($tokens, $firstStatementEnd, $closeIndex);
		$firstStatementBase = $this->detectLeadIndent($tokens, $openIndex);
		$firstStatementPattern = '/\n' . preg_quote($firstStatementBase, '/') . '(?!\n)/';
		$laterStatementsPattern = '/\n' . preg_quote($formatterBase, '/') . '(?!\n)/';

		// Handle first token after T_OPEN_TAG, which dedent may have cleared
		$firstIndex = $openIndex + 1;

		if ($firstIndex === $closeIndex) {
			// Block with no body at all, an open tag and a close tag on consecutive
			// lines: dedent cleared its only whitespace token and the runner dropped
			// it, so the close tag now follows T_OPEN_TAG directly and there is
			// nothing left to pattern match. Put the indent the close tag needs back
			// by hand.
			if ($baseIndent !== '') {
				$tokens->insertAt($firstIndex, new Token([T_WHITESPACE, $baseIndent]));
			}

			return;
		}

		if ($firstIndex < $closeIndex) {
			$firstContent = $tokens[$firstIndex]->getContent();
			if ($firstContent === '') {
				// Cleared token (from dedent): replace with code indent
				$tokens[$firstIndex] = new Token([T_WHITESPACE, $codeIndent]);
			} elseif (!$tokens[$firstIndex]->isGivenKind(T_WHITESPACE)) {
				// Non-whitespace token right after T_OPEN_TAG: insert code indent
				$tokens->insertAt($firstIndex, new Token([T_WHITESPACE, $codeIndent]));
				$closeIndex++;
				$firstStatementEnd++;
			} else {
				// Regular whitespace token. Its last line is the lead-in for the first
				// statement, which, per the comment above, statement_indentation puts at
				// $firstStatementBase rather than at real brace depth; it always needs
				// codeIndent, so it's replaced outright rather than detected via
				// $laterStatementsPattern (which reflects lines 2+, not this one).
				$lastNewline = strrpos($firstContent, "\n");
				$newContent = $lastNewline !== false
					? substr($firstContent, 0, $lastNewline + 1) . $codeIndent
					: $codeIndent;

				if ($newContent !== $firstContent) {
					$tokens[$firstIndex] = new Token([$tokens[$firstIndex]->getId(), $newContent]);
				}
			}
		}

		// Process remaining whitespace tokens
		for ($i = $openIndex + 2; $i < $closeIndex; ++$i) {
			if (!$tokens[$i]->isGivenKind([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
				continue;
			}

			$content = $tokens[$i]->getContent();

			// Last whitespace before T_CLOSE_TAG: align with <?php (baseIndent)
			if ($i === $closeIndex - 1) {
				$lastNewline = strrpos($content, "\n");
				if ($lastNewline !== false) {
					$newContent = substr($content, 0, $lastNewline + 1) . $baseIndent;
				} else {
					$newContent = $content;
				}
			} else {
				$pattern = $i <= $firstStatementEnd ? $firstStatementPattern : $laterStatementsPattern;
				$newContent = preg_replace($pattern, "\n" . $codeIndent, $content);
			}

			if ($newContent !== $content) {
				$tokens[$i] = new Token([$tokens[$i]->getId(), $newContent]);
			}
		}
	}
}

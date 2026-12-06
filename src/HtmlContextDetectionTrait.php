<?php

declare(strict_types=1);

namespace RepinsPL\PhpCsFixerHtmlIndent;

use PhpCsFixer\Tokenizer\Tokens;

trait HtmlContextDetectionTrait
{
	/**
	 * For a T_OPEN_TAG at position $index, detects the base indentation from HTML context.
	 * Returns the indent string (tabs or spaces) or null if the block doesn't need protection.
	 */
	private function detectBaseIndent(Tokens $tokens, int $index): ?string
	{
		$openTag = $tokens[$index];

		// T_OPEN_TAG must end with \n (multi-line block)
		if (!str_ends_with($openTag->getContent(), "\n")) {
			return null;
		}

		$prevIndex = $index - 1;
		if ($prevIndex < 0) {
			return null;
		}

		$prevToken = $tokens[$prevIndex];
		if (!$prevToken->isGivenKind(T_INLINE_HTML)) {
			return null;
		}

		$content = $prevToken->getContent();
		$lastNewline = strrpos($content, "\n");
		if ($lastNewline === false) {
			return null;
		}

		$lastLine = substr($content, $lastNewline + 1);

		// Last line must consist entirely of tabs or spaces (not mixed)
		if ($lastLine === '' || !preg_match('/^(\t+| +)$/', $lastLine)) {
			return null;
		}

		return $lastLine;
	}

	/**
	 * Detects the code indent from the first whitespace token after T_OPEN_TAG.
	 * Returns the indent string or null if no code indent is found.
	 */
	private function detectCodeIndent(Tokens $tokens, int $index): ?string
	{
		$firstIndex = $index + 1;
		if ($firstIndex >= $tokens->count()) {
			return null;
		}

		if (!$tokens[$firstIndex]->isGivenKind(T_WHITESPACE)) {
			return null;
		}

		$content = $tokens[$firstIndex]->getContent();
		$firstNewline = strpos($content, "\n");
		$indent = ($firstNewline !== false) ? substr($content, 0, $firstNewline) : $content;

		if ($indent === '' || !preg_match('/^(\t+| +)$/', $indent)) {
			return null;
		}

		return $indent;
	}

	/**
	 * Indentation of the line the block's first token sits on: the last line of the
	 * whitespace token right after T_OPEN_TAG, or '' when that token is not
	 * whitespace or carries mixed indentation.
	 *
	 * Reindent reads it on the formatted tokens, where it says whether
	 * statement_indentation left the block's first statement at column 0 (its usual
	 * behaviour) or shifted the whole block right.
	 */
	private function detectLeadIndent(Tokens $tokens, int $index): string
	{
		$firstIndex = $index + 1;
		if ($firstIndex >= $tokens->count() || !$tokens[$firstIndex]->isGivenKind(T_WHITESPACE)) {
			return '';
		}

		$content = $tokens[$firstIndex]->getContent();
		$lastNewline = strrpos($content, "\n");
		$lead = $lastNewline === false ? $content : substr($content, $lastNewline + 1);

		return preg_match('/^(\t+| +)$/', $lead) ? $lead : '';
	}

	/**
	 * Indentation of every line the block at $openIndex owns, in reading order: the
	 * indent of the line that follows the open tag's newline first, then the indent
	 * that follows each newline in the block's whitespace tokens, up to its close
	 * tag. Token boundaries don't matter, only the order, so the list produced
	 * before the other fixers run lines up with the one produced after them.
	 *
	 * Dedent records this for every block it leaves untouched; reindent uses it to
	 * put such a block back exactly where it was when an earlier dedented block has
	 * made statement_indentation re-indent it.
	 *
	 * @return list<string>
	 */
	private function blockLineIndents(Tokens $tokens, int $openIndex): array
	{
		$count = $tokens->count();
		$firstIndex = $openIndex + 1;

		// The open tag ends with the newline, so the indent of the first line lives
		// at the start of the token after it rather than behind a newline of its own.
		$leadIndent = '';
		if ($firstIndex < $count && $tokens[$firstIndex]->isGivenKind(T_WHITESPACE)) {
			$content = $tokens[$firstIndex]->getContent();
			$newlineIndex = strpos($content, "\n");
			$leadIndent = $newlineIndex === false ? $content : substr($content, 0, $newlineIndex);
		}

		$indents = [$leadIndent];

		for ($i = $firstIndex; $i < $count; ++$i) {
			if ($tokens[$i]->isGivenKind(T_CLOSE_TAG)) {
				break;
			}

			if (!$tokens[$i]->isGivenKind(T_WHITESPACE)) {
				continue;
			}

			if (preg_match_all('/\n([ \t]*)/', $tokens[$i]->getContent(), $matches)) {
				foreach ($matches[1] as $indent) {
					$indents[] = $indent;
				}
			}
		}

		return $indents;
	}

	/**
	 * Finds the T_CLOSE_TAG that closes the PHP block starting at $startIndex,
	 * provided the block stays within the scope the open tag was already in.
	 *
	 * A bare forward scan for the next T_CLOSE_TAG is not safe: if the PHP
	 * between the two tags closes a brace that was opened before $startIndex
	 * (e.g. the enclosing method ends and a sibling method begins before the
	 * next HTML island), that intervening code sits at a different nesting
	 * depth than the block's own contents. Treating it as part of the same
	 * block would apply this block's indent adjustment to lines that don't
	 * belong to it. Depth is tracked relative to $startIndex; hitting a '}'
	 * that isn't matched by a '{' seen after $startIndex means we've walked
	 * out of the scope the open tag lives in, so the search aborts.
	 */
	private function findBlockClose(Tokens $tokens, int $startIndex): ?int
	{
		$count = $tokens->count();
		$depth = 0;

		for ($i = $startIndex + 1; $i < $count; ++$i) {
			$token = $tokens[$i];

			if ($token->isGivenKind(T_CLOSE_TAG)) {
				return $i;
			}

			if ($token->equals('{')) {
				++$depth;
			} elseif ($token->equals('}')) {
				if ($depth === 0) {
					return null;
				}

				--$depth;
			}
		}

		return null;
	}

	/**
	 * Counts how many '{' opened between $openIndex (exclusive) and $closeIndex
	 * (exclusive) are still unmatched by $closeIndex, i.e. how deep inside
	 * control structures opened after $openIndex the close tag sits. findBlockClose()
	 * already guarantees this span never dips below the depth at $openIndex, so a
	 * plain running count is safe here.
	 */
	private function braceDepthBeforeClose(Tokens $tokens, int $openIndex, int $closeIndex): int
	{
		$depth = 0;

		for ($i = $openIndex + 1; $i < $closeIndex; ++$i) {
			if ($tokens[$i]->equals('{')) {
				++$depth;
			} elseif ($tokens[$i]->equals('}')) {
				--$depth;
			}
		}

		return $depth;
	}
}

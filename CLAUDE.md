# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Language

This project is conducted entirely in English: all code, comments, commits, documentation, and Claude Code communication.

## Project overview

A PHP library providing two custom PHP-CS-Fixer fixers that preserve base indentation of PHP blocks embedded in HTML. The fixers work in tandem: dedent (priority 1000) strips HTML indentation before formatting, reindent (priority -1000) restores it after.

## Commands

```bash
# Install dependencies
composer install

# Running the fixers (requires configuration in the host project)
# In the project's .php-cs-fixer.dist.php add:
#   ->registerCustomFixers([
#       new \RepinsPL\PhpCsFixerHtmlIndent\HtmlContextDedentFixer(),
#       new \RepinsPL\PhpCsFixerHtmlIndent\HtmlContextReindentFixer(),
#   ])
#   ->setRules(['RepinsPL/html_context_dedent' => true, 'RepinsPL/html_context_reindent' => true])
```

```bash
# Run tests
composer test
```

Always run `composer test` after making changes to verify nothing is broken.

After any significant change, check whether `README.md` needs to be updated (e.g. new features, changed requirements, modified public API or configuration).

**Always update `CHANGELOG.md`** (Keep a Changelog format) together with every user-visible change: bug fixes, new features, changed requirements. Add the entry under the upcoming version heading in the same commit as the change, so it is never left for later. When tagging a release, make sure the heading carries the version and date and that the compare link at the bottom of the file exists. Credit external contributors in the entry (e.g. "Thanks to @user for ... (#PR)").

## Development workflow

Follow test-driven development (TDD):

1. **First write a failing test** that describes the expected behavior of the new feature or bug fix.
2. **Then implement** the code until the test passes.
3. **Never modify a test to make it pass artificially**: if a test fails, fix the implementation, not the test.

All tests must be **100% end-to-end**: they invoke the real `php-cs-fixer fix` CLI via `exec()` (see `AbstractFixerTestCase::runPhpCsFixer()`). Do not test fixers by calling their internal methods directly.

No linter or CI yet: the project has no `phpstan.neon` or pipeline.

## Architecture

Four files in `src/`, namespace `RepinsPL\PhpCsFixerHtmlIndent\` (PSR-4):

- **HtmlContextDetectionTrait**: shared logic: `detectBaseIndent()` detects the base indent string (tabs or spaces) from the preceding `T_INLINE_HTML`, `findBlockClose()` finds the matching `T_CLOSE_TAG` without leaving the scope the open tag lives in, `braceDepthBeforeClose()` counts braces opened in the block that are still unclosed at its close tag, `blockLineIndents()` lists the indentation of every line a block owns, in reading order, so a snapshot taken before the other fixers run lines up with one taken after them.
- **HtmlContextDedentFixer** (`RepinsPL/html_context_dedent`, priority 1000) runs before other fixers,, strips base HTML indentation from PHP blocks and T_INLINE_HTML trailing tabs so formatting fixers (like `statement_indentation`) work on "clean" code.
- **HtmlContextReindentFixer** (`RepinsPL/html_context_reindent`, priority -1000) runs after all fixers,, restores base indentation to both PHP blocks and T_INLINE_HTML while preserving the formatting applied in the HTML context.
- **IndentRegistry**: static registry for sharing one entry per multi-line block between dedent and reindent fixers: `['base' => ?string, 'code' => string, 'depth' => int, 'lines' => list<string>, 'dedented' => bool]`. An entry is pushed for **every** multi-line block, whether or not dedent moved it; `dedented` says which it was, and for a block dedent left alone `lines` carries the per-line indent snapshot reindent needs to put it back. Both fixers iterate tokens in the same reverse order, so push/shift ordering is guaranteed.

### Key technical decisions

- Both fixers iterate tokens **in reverse** (from end to start) so modifications don't shift indices of earlier tokens.
- Dedent strips trailing tabs from `T_INLINE_HTML` before `<?php` and stores the base indent in `IndentRegistry`; reindent reads from the registry and restores the tabs. This ensures fixers like `statement_indentation` don't see the HTML context indent and add unwanted extra indentation.
- `findBlockClose()` tracks brace depth relative to the open tag and returns `null` when it meets a `}` that closes a scope opened *before* the open tag (e.g. the enclosing method ends before the next HTML island). Without this guard a block would be treated as spanning up to an unrelated close tag in a sibling method, and the indent adjustment would mangle everything in between (issue #1).
- Blocks whose braces are unbalanced at their own close tag (`braceDepthBeforeClose() !== 0`, e.g. `if ($x) { ... ?> <p>...</p> <?php }`) are **skipped entirely** by both fixers. Dedent still pushes a registry entry (with `closingDepth` and the per-line snapshot) to keep push/shift aligned, and reindent takes the `restoreUntouchedBlock()` path for it instead of formatting it. Dedenting such a block would desync `statement_indentation`'s view of the still-open scope for the rest of the file, and reindent cannot reach the later island to correct it. Stock fixers handle these blocks correctly on their own.
- Dedent uses `clearAt()` instead of removing tokens. php-cs-fixer's runner calls `Tokens::clearEmptyTokens()` right after each fixer that changed the tokens, so by the time reindent runs the cleared whitespace token is gone and the block's first code or comment token sits directly after `T_OPEN_TAG`. `reindentBlock()` therefore handles the first token by kind: a `T_WHITESPACE` token gets its last line replaced with `codeIndent` outright (the formatter puts it at `firstStatementBase`, not at real brace depth, so the strip pattern cannot be used there); any other token, code **or comment**, gets a new `T_WHITESPACE` with `codeIndent` inserted in front of it. Never rewrite a comment token's content (see `FirstLineCommentBlockTest`).
- A block with **no body at all** (open tag and close tag on consecutive lines) is the degenerate case of the above: dedent clears its only whitespace token, the runner drops it, and the close tag then sits directly after `T_OPEN_TAG`, so the block spans no tokens and every pattern in `reindentBlock()` has nothing to match. `reindentBlock()` detects `firstIndex === closeIndex` and inserts a `T_WHITESPACE` with `baseIndent` before the close tag (see `EmptyPhpBlockTest`).
- Reindent strips the formatter's base indent before re-applying `codeIndent` (`detectFormatterBaseIndent()` → `/\n{formatterBase}(?!\n)/`). When a block is nested inside an outer control structure split across an HTML island (e.g. `if ($x) { ?> ... <?php $a; $b; ?>`), `statement_indentation` shifts every line right by the outer scope depth; without stripping that shift, sibling statements after the first would gain an extra indent level. `formatterBase` is the minimum indent among block lines preceded by a newline, measured past the first statement and stopping **one token short of the close tag**: that last whitespace token holds no statement line, `reindentBlock()` aligns it with `baseIndent` separately, and the formatter does leave it at column 0 in some shapes (e.g. when the preceding block has no body), which would drag the minimum to `''` and leave the real shift in place. The negative lookahead prevents adding indentation before empty lines.
- `reindentBlock()` splits the block at `firstStatementEndIndex()`. `statement_indentation` opens a *statement* scope on the `T_INLINE_HTML` preceding the open tag, and inside it lines keep their relative offsets (after dedent, column 0) instead of the enclosing scope's indent. That scope covers the block's **whole first statement**, however many lines it spans, so those lines carry a shift of their own (`firstStatementBase`, usually empty) while everything past the boundary carries `formatterBase`. Each region is stripped with its own base before `codeIndent` is added. `formatterBase` is therefore measured past the boundary; measuring from the first token instead lets the first statement's relative-zero lines drag the minimum to `''` (issue #3).
- `firstStatementBase` comes from `detectLeadIndent()`: the indent of the block's **first line** only. It is normally empty, but when an earlier block in the same scope was dedented to column 0, `statement_indentation` shifts the whole block right by the enclosing scope's indent, first statement included, and that shift shows up on this one line. It must not be measured as a minimum over the first statement's lines: the continuation lines of a multi-line statement carry legitimate relative indent on top of the shift (a fluent chain makes every one of them deeper), so a minimum would strip a level the code is entitled to (see `PerCsWithTabsTest`, `PerCsWithSpacesTest`).
- `firstStatementEndIndex()` must agree with `statement_indentation` on where that statement ends, or the boundary lands inside it and later statements gain a level anyway. Beyond brace/paren/bracket depth this means: `else`/`elseif`/`catch`/`finally` carry the statement on past a `}` (`continuesStatement()`), alternative-syntax blocks count as a depth level of their own (they open no brace, so the first `;` in their body would otherwise end the scan), and a `while` after `}` only continues the statement when the matching `{` belongs to a `do`; treating every `while` as a do-while swallows a plain `while` loop that merely follows an `if` block.
- Reindent restores every block dedent left alone from a per-line snapshot (`restoreUntouchedBlock()`), rather than computing a correction for it. Dedenting a block to column 0 makes `statement_indentation` record an empty "previous line indent" and re-indent what follows in the same scope, including blocks this pair does not format. The shift it applies is **not uniform**: within one block a line can gain a level while another drops to column 0, and the per-run increment observed in real files runs to several indent levels, so no constant-offset repair works. Dedent therefore records `blockLineIndents()` for such a block before touching anything (blocks are visited in reverse, so the current one is still pristine) and reindent writes those indents back line by line, guarded by `IndentRegistry::hasPendingDedented()` (an earlier block was actually dedented) and skipped when the line count no longer matches, since another fixer adding or removing a line is not this fixer's business. This replaces the old `fixSpuriousIndentAfterOpenTag()`, which could only shift the block's first line and was therefore limited to the top level (`isTopLevel()`); both are gone. With reindent enabled without dedent there is no snapshot, so such a block is left as the run produced it.
- `rewriteLineIndents()` consumes the snapshot with a `preg_replace_callback()` whose callback is a **plain closure taking `&$position` by reference**, not an arrow function: arrow functions capture by value unconditionally, so the counter would never advance and every line past the first would take the same entry. When the rewrite empties a whitespace token (a lead token whose recorded indent is empty) it must `clearAt()` it: an id-based `Token` cannot carry an empty string.
- A block is unprotected more often than it looks: `T_CLOSE_TAG` swallows the newline after `?>`, so when nothing but that newline separates two blocks, the `T_INLINE_HTML` between them is bare indentation with no newline and `detectBaseIndent()` returns `null`. Such a block goes down the `restoreUntouchedBlock()` path, not the protected one (see the second case in `ContaminatedBlockIdempotencyTest`).
- Base indentation detection supports **tabs or spaces** (`^(\t+| +)$`), but not mixed tabs and spaces on the same line.
- Requirements: PHP >= 8.0, php-cs-fixer ^3.0.
- **Never rely on transitive dependencies**: every package used in the code must be explicitly declared in `composer.json` (`require` or `require-dev`).
- **Minimize dependencies**: avoid adding packages unless they are truly essential and provide significant value over native PHP solutions. Prefer built-in PHP functions (`exec`, `proc_open`, etc.) over convenience wrappers.

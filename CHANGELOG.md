# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/).

## [0.1.7] - 2026-12-06

### Fixed

- The fixers were still not idempotent in general: 0.1.6 fixed the two reported shapes, but across a matrix of 48 layouts (three shapes of the preceding block, with and without an HTML line between the two, eight shapes of the block itself) 18 still grew by one or more indentation levels on every run and 13 lost indentation on the first one. Every one of them involves a block that dedent deliberately leaves alone: no HTML base indent, a close tag outside the scope its open tag lives in, or braces still unbalanced at that close tag. Once an earlier block has been dedented to column 0, `statement_indentation` re-indents such a block too, and the shift it applies is not uniform (one line can gain a level while another drops to column 0), so no constant-offset repair can undo it. Dedent now records the indentation of every line of every untouched block before any fixer runs (`blockLineIndents()`, stored as `lines` in `IndentRegistry`), and reindent puts those lines back exactly as they were (`restoreUntouchedBlock()`), which replaces `fixSpuriousIndentAfterOpenTag()` and its top-level-only restriction. All 48 layouts now come out of three consecutive runs unchanged, with tabs and with spaces, under `statement_indentation` and under `@PER-CS`.

## [0.1.6] - 2026-12-06

### Fixed

- The fixers were not idempotent: every run of the formatter added one more indentation level to part of a PHP block, without bound. It took a block preceded by another, already dedented block in the same scope, with that scope opened in an earlier PHP island (`<?php if ($a) { ?>` ... `<?php } ?>`). Dedenting the earlier block to column 0 makes `statement_indentation` shift the whole later block right by the enclosing scope's indent, its first statement included, and reindent added `codeIndent` on top of that shift instead of stripping it first. `reindentBlock()` now measures the shift of the first statement from the indent of its own first line (`detectLeadIndent()`), the only line of a multi-line statement that carries the shift and nothing else.
- The same unbounded growth in a block with no HTML base indent of its own, which happens whenever nothing but the close tag's newline separates it from the preceding block, so the `T_INLINE_HTML` in between holds no newline for `detectBaseIndent()` to work from. Such a block went to `fixSpuriousIndentAfterOpenTag()`, which could only strip the leaked indent down to column 0 and therefore refused to touch anything below the top level. Dedent now records every block's original first-line indent in `IndentRegistry`, so the repair puts the block back where it was and works at any nesting depth. This removes the "contamination inside an unclosed outer scope" limitation from the README.
- A statement after the first one gained an extra indentation level when the preceding block in the same scope had no body (`<?php` and `?>` on consecutive lines). `detectFormatterBaseIndent()` was measuring the whitespace token before the close tag, which the formatter leaves at column 0 in that shape, dragging the detected shift down to zero; that token holds no statement line and is now excluded.
- A block with no body at all lost the indentation of its close tag. Dedent clears the block's only whitespace token, the runner drops the emptied token, and reindent then saw a block spanning no tokens at all and skipped it; `reindentBlock()` now restores the close tag's indent in that case.

## [0.1.5] - 2026-08-25

### Fixed

- A second (or later) top-level statement in a PHP block gained a spurious extra indentation level when the block's first statement spanned multiple lines (e.g. a call with a multi-line array argument) and the block sat inside a real, still-open brace scope (e.g. a class method). `detectFormatterBaseIndent()` was scanning into the first statement's own lines, whose relative-zero indentation isn't `statement_indentation`'s real-depth shift, which dragged the detected shift down to zero and left the later statement's already-shifted lines with `codeIndent` added on top instead of stripped first ([#3](https://github.com/repinspl/php-cs-fixer-html-indent/issues/3)). Thanks to [@brianlmoon](https://github.com/brianlmoon) for reporting and fixing it ([#4](https://github.com/repinspl/php-cs-fixer-html-indent/pull/4)).
- The same over-indentation in three more shapes of a first statement, where the detected boundary landed inside it: an `if`/`else`, a `try`/`catch`/`finally` (the `}` closing the first branch is not the end of the statement), and alternative syntax such as `if ($a): ... endif;` (which opens no brace, so the first `;` of its body was taken as the end).

## [0.1.4] - 2026-08-22

### Fixed

- `findBlockClose()` no longer treats a PHP block as spanning past the brace that closes its enclosing scope (e.g. a method ending before the next HTML island), which mangled the closing brace and the next method's signature ([#1](https://github.com/repinspl/php-cs-fixer-html-indent/issues/1)).
- PHP blocks whose braces are unbalanced at their own close tag (e.g. an `if`/`foreach` split across an HTML island) are now left untouched by both fixers instead of desyncing `statement_indentation` for the rest of the file.

Thanks to [@brianlmoon](https://github.com/brianlmoon) for reporting, fixing and testing both issues ([#2](https://github.com/repinspl/php-cs-fixer-html-indent/pull/2)).

## [0.1.3] - 2026-07-14

### Fixed

- Spurious indentation leaking into an unprotected PHP block (one with no HTML base indent) after an earlier block was dedented to column 0. The reindent fixer now strips that leaked indent from top-level blocks.

## [0.1.2] - 2026-06-05

### Fixed

- Statements after the first one in a PHP block nested in HTML, inside a control structure split across an HTML island (e.g. `if ($x) { ?> ... <?php $a; $b; ?>`), were indented one level too deep.

## [0.1.1] - 2026-03-10

### Fixed

- `IndentRegistry` push/shift desync across multiple PHP blocks, which made HTML-nested blocks lose their indentation and `<script>`-embedded blocks gain a wrong one.
- Inline PHP blocks (`<?php echo ... ?>`) are now consistently skipped by both fixers.

### Added

- Contributing section in README.

## [0.1.0] - 2026-02-28

### Added

- `HtmlContextDedentFixer` (priority 1000): strips base HTML indentation from PHP blocks before formatting.
- `HtmlContextReindentFixer` (priority -1000): restores base HTML indentation after all fixers run.
- Support for both tab-based and space-based indentation (auto-detected from HTML context).
- `IndentRegistry` for sharing indent data between dedent and reindent fixers.

[0.1.7]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.6...v0.1.7
[0.1.6]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.5...v0.1.6
[0.1.5]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.4...v0.1.5
[0.1.4]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/repinspl/php-cs-fixer-html-indent/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/repinspl/php-cs-fixer-html-indent/releases/tag/v0.1.0

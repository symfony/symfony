---
name: pr-authoring
description: >
  Hold your own work to the review standard of this repository, so that a change
  is merge-ready when it is opened. Use when the user asks to fix an issue, to
  add a feature, to refactor, or to make any other change to this codebase, and
  read it before writing the first line of code.
---

# Authoring a pull request

## Consult the review standard first

- Read `.agents/skills/pr-review/SKILL.md` and `.agents/skills/pr-review-merge-prep/SKILL.md` in full before writing code. The first one contains the method for any project, the second one the rules of this repository. Together they state what a change must satisfy to be merged here.
- These skills speak from the reviewer's seat, and every requirement in them applies to the code you write yourself. A reviewer will check your pull request against them, so check your work against them first.
- This skill says when to consult the review skills and what to do with the answer. It repeats only the rules that apply to every keystroke, listed under House rules below, so that they apply even before those skills are open. When they seem to disagree with this skill, `pr-review-merge-prep` decides.

## Before writing code

- Choose the target branch before the first commit, with the branch rules of `pr-review-merge-prep`. The target decides which APIs the code may use, which test style it follows, and where the changelog entry goes. Changing it later means rewriting the change, not rebasing it.
- Re-derive the problem from the code, whatever the issue or the request says it is. A report describes a symptom. Work from the cause you found yourself.
- Look for an open pull request on the same bug or feature, by any author. A bug that only shows on a higher branch may already be fixed on a lower one, waiting for the next merge-up. Check the recent merges there.
- Reproduce the current behavior with a probe or a failing test before changing anything. A fix for a problem you never saw happen cannot be verified.
- Run the public-API challenge of `pr-review` against your own design before you build it, not after. Dropping a method that is not needed costs nothing at that point. Defending one that is not justified costs a whole discussion later.
- When a change adds, renames, changes, deprecates or removes public API, read `.agents/skills/public-api/SKILL.md`. It explains what a minor version may change, how to make the other changes in two steps, and how to name things.

## While working

- Keep the diff to what the request needs. Unrelated cleanups make the change harder to review, and they can pull it toward another target branch. Report what you find outside that scope, or send it as its own pull request.
- Group your own fixes. When you already have an open pull request on the same branch and topic, add a commit to it instead of opening another one. The topic can be one component, or one kind of bug across components. Never stack a pull request on another open one of yours.
- Apply the house rules of the review skills to everything you produce. That covers tests first, comments, tone, attribution, the order of methods and plain English.

## Running the tests

- Run one component at a time, by path: `./phpunit src/Symfony/Component/<Name>`, and the same form for `src/Symfony/Bridge/<Name>` and `src/Symfony/Bundle/<Name>`. Everything under `src/Symfony/Contracts` is a single suite: `./phpunit src/Symfony/Contracts`.
- Never run the whole monorepo at once. It takes hours, and it buries the failure you are looking for.
- Narrow to one test file or one filter while iterating, then run the full suite of every touched component before calling the change done.
- Read the summary line, not the exit status alone. A run can end with `Tests: N, Failures: 1`, or die on a fatal error before any banner, and colour codes sit in front of those words.
- After every rebase or merge, rerun the tests of the patched components. A replay that raised no conflict still produces broken code. Run the rebase or merge itself non-interactively, with `GIT_EDITOR=true`.

## Before opening it

- Review your own diff with the review skills, as if someone else had written it. Run the checks they ask a reviewer to run. Revert-verify each new test, probe the edge cases, and check every borrowed symbol against the declared version constraints. Check that the changelog and upgrade entries are in the unreleased section. Run the full suite of every touched component, and the style tool.
- Apply what that pass finds. Do not file the findings in the description as known limitations, because a reviewer reads them as work left undone.
- Shape the commits before pushing. Each message matches its diff, and the structure has a meaning, such as a failing test followed by the fix.
- Write the title as `[Component] Verb the rest`, in the imperative and without a final period.
- Write the description for someone who never saw the request. Fill the header table, then write one to three plain sentences on what changes and why. Link related pull requests instead of restating them, as in `Similar to #NNNNN` or `Found while reviewing #NNNNN`. Use no headings and no sections. For a new public API, add a short code block showing it, and the points the documentation must cover.
- When the pull request bundles two changes, say in the first paragraph why they belong together, and offer to split them. Otherwise a reviewer asks for the split, or rejects the smaller half (#65899).
- When the change started from published work by someone else, such as an article or another library, link it in the description. Say how your design differs from it.
- Run every code snippet of the description against the branch, including the exception messages it quotes. An example that does not run is worse than none.
- Report the checks you ran, their results and what you did not cover to the user who asked for the change. The description is not a test report.
- A change on a maintained branch gets merged up. When a higher branch needs a different shape, end the description with a `Merge-up to <branch>:` paragraph. Give the declarations to add, the style that branch expects, or the resolved code itself, and say whether you ran it there. Put long notes in a `<details><summary>Merge-up notes</summary>` block. The merge-up skill reads those notes from the merge commit, so the merger does not have to find the resolution again.

## Opening it

- Opening a pull request, pushing to it and commenting on it are outward actions. Ask the user before the first one, unless they already asked for the pull request.
- Right before opening it, search again for a pull request on the same topic. Contributors fix the same failing CI job while you work, and a duplicate gets closed (#65871 and #65872).
- Push the branch to a fork. Never push a working branch to the upstream repository.

## House rules

These apply whether or not the review skills are open. They cover inherited content too, such as a commit you amend or a patch you rebase.

- Use TDD. The failing test comes first, the implementation second, and the full suite of the touched component last.
- Write code comments sparingly, only where they add value the code cannot express. A test method or a test helper has no docblock and no narrating comment. The test name and the assertions say what the test checks. The comment that stays in a test explains why a fixture looks wrong on purpose. Never reference an issue or a pull request from code or from tests.
- No em-dashes, no `Co-Authored-By` trailer and no credit to AI tools, anywhere. This covers code, commit messages, pull request titles and bodies, review comments and issue comments.
- Keep a factual tone in everything published. Use plain English, with common words, short sentences and one idea per sentence. Most readers are not native speakers.

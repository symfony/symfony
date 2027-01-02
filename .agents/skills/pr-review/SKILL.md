---
name: pr-review
description: >
  Review a pull request rigorously and make it merge-ready, in any project.
  Covers the root cause, the tests, new public API, resource use on untrusted
  input, CI triage, batches of PRs and the rework of a contributor's branch.
  Use when reviewing one or several PRs, verifying a submitted fix, retargeting
  or amending a PR before its merge, or checking your own change before opening
  a PR.
---

# Reviewing a pull request

This skill is the method. The project decides the conventions. Read its AGENTS.md, its contribution rules and its own review skill first, for example `pr-review-merge-prep` on symfony/symfony. When they disagree with this skill, the project wins. Look there for:

- the maintained branches, and which one a bug fix or a feature targets;
- the duties on the changelog, the upgrade notes, the deprecations and the documentation;
- the backward compatibility promise;
- how to run the tests and the style tool;
- the CI jobs that fail for known reasons, and what the bots do.

When the project doesn't say, look at what its last merged PRs did.

## Reviewing

- Re-derive the root cause from the code. Do not trust the PR title, the description or the author's analysis. Verify every claim yourself, with small probe scripts when reasoning alone leaves doubt.
- Read the whole discussion before judging. That means the linked issue, the PR comments, the reviews and the inline comments. Compare each reviewer request with the current diff, and flag the requests that were ignored or only partly applied. An issue that a bot closed was inactive, not rejected. Respect the decisions already taken in the thread. When you contradict another maintainer, say so openly and give the reason.
- Read around the diff. Read the whole file, the callers of a changed method, the sibling implementations and the code of the library that the change relies on. Ask whether an existing helper already does this. Ask also whether the change makes a workaround obsolete, such as a test override or an ignore rule.
- Check the claims of the description, not only its table. Some projects archive the description in the merge commit, so a wrong reason stays in the history. A change can be right while its stated reason is wrong.
- Judge the approach before the bugs. Sometimes every fix needs the code to understand two formats, or the patches keep growing around one ambiguity. Then the approach is wrong, even if a maintainer welcomed the idea before. Say so and pick a side. For example, symfony/symfony#67555 added `{#tag}` markup to messages where MessageFormat plurals already give `{#` a meaning.
- A real bug is not always worth a fix. Find out who can hit the bug. Look for a report, or write the example that a real app would run. Then compare that with the code that the project must maintain. When nobody reported the bug and only extreme or artificial input triggers it, accept only a fix of a few lines. Otherwise look for a smaller fix, or decline the PR. Crashes, lost data and security problems are different. Fix them even when they are rare.
- Classify the change first, as a feature, a bug fix, a minor change or a change to tests only. The category decides the target branch, the changelog and the merge commit.
- Check the target branch in both directions. Find the commit that introduced the flaw and probe the older maintained branches directly. The reported symptom and the underlying flaw can have different oldest branches, so check both.
- Challenge every added public or protected method, property, option, parameter and class. Write the use case with the API that already exists, and run it. Accept the addition only when that attempt fails, or when it only works through internals that the project does not promise to keep. An alternative that runs is not automatically a refusal. Ask whether users would find that alternative, what they must get right by hand, and what errors they get. Saving a few calls is not a reason, because public API stays for a whole major version. Apply the same test to the API you add yourself during the review.
- Report that attempt whichever way it went. When it failed, the report justifies the addition and helps the decision survive the discussion. When it succeeded, end with the working snippet rather than a plain refusal, so the author leaves with a solution.
- Give the same scrutiny to changed behavior of existing public API. It is riskier than an addition, because nobody opts into it. Find out what depends on the current behavior before accepting the change. A diff that edits existing fixtures, expectations or snapshots to make them pass announces such a change.
- Revert-verify every new test. Restore the base version of the changed source, keep the new tests, and confirm that the tests fail with the expected error. A test that also passes on base protects existing behavior but does not prove the fix. Say what each test is for. When a fix has several parts, revert each part on its own, for example remove the wiring but keep the method, or replace a helper with its simplest wrong version. Each part needs a test that fails without it. A test that fails on base only with "Call to undefined method" proves that the method exists, not that the fix works.
- A PR that only adds tests must protect a behavior that no other test protects. To check this, break the code in a way that a real change could. The new tests must then fail, and all the tests that the package has on the base branch must still pass. A new test that fails when the code is broken is not enough, because an older test may fail for the same reason. When the older tests catch every break you can think of, decline the PR. The same goes for a PR that only regroups or renames tests. Extra tests take time to run and to maintain, and they make conflicts when branches are merged.
- The description of a PR that only adds tests must include the proof that they add coverage. The proof is a change in the code that makes the new tests fail while all the older tests still pass. Ask the author for the proof when it's missing. Then try it yourself, because the author may have run only the new tests.
- When a PR removes tests as duplicates, check the reverse. Each break that the removed tests catch must still be caught.
- Undo a revert-verify without destroying the working tree. `git checkout <base> -- <paths>` also writes the base version to the index. Restoring with `git checkout -- <paths>` then reads from that index and silently discards every fix made during the review. Commit or amend first and restore with `git checkout HEAD -- <paths>`. Confirm with `git diff --stat` before trusting the next test run. Do not use `git stash` for this, because all the worktrees of a repository share one stash.
- Use three-state verification to judge a rework. Run the same checks on the base (bug present), on the PR as submitted (what it really does) and on the final state (fixed). The pattern of failures across the three states is the proof.
- Validate a test harness before trusting it. Run it on the known-broken state and watch it fail. A check that cannot tell "read the right thing" from "fell back to a default" proves nothing, so give each outcome its own marker.
- List the edge cases and run them. Do not accept plausible reasoning when a probe can answer. Think of nullable, union and interface types, empty input, recursion, encodings, and interaction with sibling state. When a rewrite must keep the behavior, such as a faster regular expression, compare the old and new code on many random inputs. Include every character a caller can pass, such as whitespace, quotes and backslashes. The rewrite of `HeaderUtils::split()` broke whitespace separators that its tests never used (symfony/symfony#66489).
- When a fix changes how one of several sibling implementations behaves, check the same case in the others. The adapters or bridges of one library must agree, and they must follow what the platform itself does.
- Check every symbol that the change borrows from another package against the version constraint of that package, in `composer.json` or in `package.json`. The oldest version allowed may not have a symbol added recently. The code is then broken for anyone on that version, even when the CI is green. The call site needs an existence guard, or the test belongs in the package that defines the code. The installed dependency can also be a dev version with more API than any release, so check the published source of the oldest allowed version.
- Check that new tests run everywhere the CI runs them. On Windows, `sys_get_temp_dir()` returns backslashes, so build expected paths with `realpath()` or normalize the separators. On 32-bit platforms, integers above 2^31 become floats. A timing assertion needs a margin of milliseconds. A tolerance within a microsecond of a rounding step is broken, not flaky.
- Test at the layer where the defect lives. Assertions on intermediate state, like service wiring or generated config, cannot catch a bug that only appears later. When the bug appears at runtime, in the browser or in a real tool run, the test must go there.
- Recorded fixtures, such as the responses of an API, must be recorded again, never edited by hand. A test that replays an invented response stays green and proves nothing. Run a change to the integration of a service against the real service. When you can't, say so.
- Test composition. Run the tests on the PR merged into the current base tip, not only on its own head. When sibling PRs touch the same area, also run the combined result.
- Check the changelog and documentation duties in both directions. A missing entry and a needless entry are both defects. An entry belongs in the section of the unreleased version, and contributors often file it under a version that already shipped.
- Rule out the false positives before you report a finding. Your own commands create files, such as `composer.lock`, so check that a file is tracked before you call it committed. Check that a list is sorted before you call an entry misplaced. When every sibling omits an option, the omission is the convention.
- A finding that you did not verify is a question. Verify it, or write it as a question.
- When the author answers or pushes, compare the head with the one you reviewed. Read the inline replies too, since the main thread doesn't show them. "Fixed" is a claim, even when the author applied your own suggestion. Verify the change again, and break the fix to see its test fail.

## Design rules

- Standards first. When the project differs from a specification, or from the tool that defines a convention, match the standard exactly. Drop the local variant while it is unreleased. Check the source of the reference implementation, not only its documentation.
- Prefer fixing a wrong behavior over adding an option to opt out of it, and state the impact in the description. An opt-out keeps the wrong default for everyone and adds API for a whole major version.
- Do not add an interface method whose implementation is "pass `$this` to a helper". A decorator that forwards the call returns something bound to the inner object. A decorator that implements the method again ignores what the inner object does differently. Pass the object to the helper as an explicit argument instead.
- Library code must not depend on the name of the environment it runs in, such as `dev` or `prod`. Use an explicit option.
- Generated files must be reproducible. The same sources must give the same bytes, whatever the machine, the clock or the order of the filesystem.
- Check state that outlives a request. Long-running runtimes, such as FrankenPHP worker mode, RoadRunner or Swoole, keep objects between requests. An object that changes its own properties while handling a request must be reset before the next one. A counter updated by an enter/leave pair without `try`/`finally` stays wrong after an exception.
- Check every change to the dependencies. A package belongs in `require` only when the code cannot work without it. A type hint on an optional class is not enough.
- When the diff touches unserialization, a destructor, a signature check, or a file, process, XML or URL sink, review it for security too. Use the security review skill of the project when there is one.

## Resource use

- Expect large and hostile input. Request data, uploaded files, messages, parsed files and API responses can come from an attacker. Check each loop, recursion, regular expression and cache that the diff adds or changes. Ask how its cost grows with the size of the input. When in doubt, time a probe on inputs of 10 KB, 100 KB and 1 MB. Linear code takes ten times longer at each step, quadratic code a hundred times. Judge the cost where nothing stops it. A web request stops after `max_execution_time`, but a worker or a command has no time limit. The cases below are examples, not a complete list.
- Recursion on input needs a depth limit. A deep recursion overflows the native stack after a few thousand levels, and the process crashes. This also applies to the code that serializes, compares or destroys a deep structure. The limit must count every construct that adds a level, not only the obvious nesting syntax. Probe with 100,000 levels.
- Look for work that is repeated for each item. A search can scan the rest of the input again after each match. A loop can compare each element with all the previous ones. A context can grow with each item and be copied again for each child. Library calls can be quadratic too. Use array keys for lookups, and walk the input once.
- A regular expression applied to input must not backtrack much. Backtracking grows when two parts of a pattern can match the same characters, like `.*.*` or `\s*` next to `.*`. Probe with a long input that almost matches. When `pcre.backtrack_limit` is reached, `preg_match()` returns `false`, and `!preg_match()` reads that as no match. Check that this outcome is safe.
- A cache filled from input needs a size limit. Static properties and the properties of shared objects live as long as the process. In a worker they grow with every message, and a single request with many distinct values can use all the memory. Resetting objects between requests does not help against that single request. Keys should come from a finite set, like class names or configuration. Otherwise cap the number of entries, and skip values too long to be reused.
- Keep values that change on every call out of a cache key, like a trace id or a list of collected errors. Such values make every key new, so the cache only grows. A key must still include everything that changes the cached value. Otherwise the cache returns the result computed for another context. An object id is not a stable key, since a freed object gives its id to the next one. Use a `WeakMap` instead.
- A single request must not be able to ask for unlimited work. When the input lists things to do, like aliases to expand or entries to process in one batch, limit their number. A duration or a size computed from input needs a cap too.
- Test the limit, not the clock. Assert the exception at the first input over the limit, or the size of the cache after many distinct inputs. When only time can show the fix, use an input that takes seconds on the base and milliseconds with the fix. Slow CI machines then can't make the test flaky.

## CI triage

- Account for every failing CI job. Reproduce the failure when possible and classify it as caused by the PR or pre-existing. A red job nobody can explain is a finding. Before blaming the PR, reproduce the failure on the base branch, since local environments have their own failures.
- Check the date of a baseline run, not only its result. The CI installs current dependencies on every run. A branch that saw no push for hours keeps a green run that today's dependencies would turn red.
- A PR without any check run usually has conflicts, because GitHub cannot build its merge commit. Ask for a rebase, since a rerun does nothing. After a base change, the checks keep the results of the old base until the next push.
- Read the reports of static analysis and style tools as hints, not as verdicts. Before changing code for a report, probe whether the flagged branch is reachable with real input. Never add an annotation, a cast or an ignore rule only to silence a tool. Never patch a line that the PR does not touch to make a check pass.

## Making it merge-ready

- Preserve the contributor's authorship. Amend into their commit, or rebuild their commits with the same author. Keep a commit structure that has meaning, such as a tests-then-fix pair. A commit message must always match its diff.
- Authorship is two fields. Amending keeps the author and rewrites the committer, and the committer stays in public history. Never pass a placeholder identity to `git commit` or `git rebase`. Check with `git log -1 --format='%an <%ae> / %cn <%ce>'` before every push.
- Follow TDD for the fixes that you add too. The failing test comes first, the fix second, and the full suite of what you touched last.
- When the review finds a bug in what the PR changes, amend the fix into the PR. A bug that was there before, in code the PR does not touch, gets its own PR on its oldest affected branch.
- Retargeting to another branch is a rewrite, not a copy. Write the fix with the APIs, the test style and the tool versions of the target branch. Rebuild the tests that depend on what the target branch lacks. When a newer branch needs a different shape, record the resolution of the merge-up in the description.
- When the rework sits in local commits on top of the contributor's, squash before rebasing. Otherwise the rebase replays the original commit first and conflicts with content the rework already replaced. Squash with `git reset --soft` to the sha of the parent, never to `origin/<branch>`, which moves whenever something fetches. After any squash or rebase, compare the file list and the patch of each file with the version before. A new path or a larger deletion count is damage until proven otherwise.
- A conflict-free rebase can still produce broken code. An import may only exist on the source branch, or a test runner may ignore newer test syntax. The test run decides, not the rebase. Rebuild the generated files that the project commits, such as a `dist/` directory.
- Rebase only when it is needed, for example when the PR conflicts with its base or when the CI needs changes from the base. Otherwise the merge happens on the current tip anyway. When you rebase, use the current base tip and confirm that the parent commit equals it. Check again just before pushing, because active repositories move. Run rebases and merges non-interactively, with `GIT_EDITOR=true`.
- Run scoped tests while iterating, and the full suite of what you touched before calling it done.
- Judge a style tool by its exit code. Output formats vary, so a search in the output can miss an issue.
- Change the base of the PR before pushing, never after. The CI reads the base branch at push time. A branch rebased onto a new base and pushed while the PR still points at the old base is compared with the wrong branch.
- Push to the real head of the PR with an explicit `HEAD:<head-branch>` refspec. The repository name of the fork can differ from the upstream one, so query it. Take the lease on the head you reviewed, with `--force-with-lease=<branch>:<reviewed sha>`. If the live head moved, read the new commits first. Maintainers cannot push to a fork owned by an organization, even though the API reports `maintainer_can_modify: true`. Check `head.repo.owner.type` before preparing a rework you plan to push.
- Update the title, the description, the labels, the base and the milestone to match what the PR has become.
- Apply corrections instead of suggesting them. Asking the contributor for a title, a changelog wording or a one-line fix only delays the merge. This includes the contributor's code comments and test names, when they describe something the code does not do. Keep questions for the design choices that belong to the author.

## Batch review

- Each PR needs its own reason to be merged, even when many similar PRs arrive at once. Being correct, small and green is not a reason. Write down what the project gains before you approve. This can be a bug that users can hit, a measured gain, or a behavior that no test protected. When you can't write this sentence, don't merge the PR. Ask the author to slow down when PRs arrive faster than you can review them.
- Group small PRs when they follow the same idea, or when they change the same package in the same way. Squash them into one PR, keep the authors as authors or co-authors, then close the others with a link to that PR. One PR needs one review, one CI run and one merge commit. Ask the author to group such changes from the start next time. Don't group changes that you may want to revert separately, like two unrelated bug fixes.
- To review many PRs, run one subagent per PR, each in its own git worktree. Parallel runs must never share mutable state.
- Fetch all PR heads first, in one command, into stable refs outside `refs/heads/`, such as `refs/reviews/pr-<number>`. Agents must not depend on `FETCH_HEAD`.
- Disable checkout hooks inside worktrees. Reuse the dependencies of the main checkout only if all PRs target the same branch and nothing installs there during the batch. Otherwise give each worktree its own install.
- Never let agents touch the main checkout. It belongs to the user, and so do its branches. Check out worktrees detached, since a branch checked out in a worktree is locked for the whole repository.
- Run trial merges, rebases and cherry-picks with `git -c rerere.enabled=false`. The rerere cache is common to all worktrees, and a throwaway resolution recorded there comes back in the next real merge.
- Give every agent the same brief. It contains the standard above and the rules of the project, plus the batch-wide checks, such as the target branch and the composition with sibling PRs. Ask for a structured report with verdict, root cause, branch conclusion, and findings with evidence.
- Before confirming or refuting a finding of an agent, probe a clean worktree at the PR head. An agent often leaves its own fix uncommitted in its worktree, so probing that worktree tests the agent's fix, not the PR.
- When an agent stalls or dies, resume it with a message that says where it was and which constraints apply. Do not restart the review from scratch.
- Remove each worktree once its PR is merged or closed.

## Publishing

- Pushing to a PR, editing it, reviewing it and commenting on it are outward actions, published under the user's account. Show the text and ask before the first one, unless the user already asked for it.
- Fetch the thread and the live description again right before posting or editing. The author or another maintainer may have answered while you worked.
- Keep the description short and current. Write it for someone who never saw the discussion, not as a review log. Put what changed during the review in a comment.
- Keep each review comment to the request and its evidence. The details go to the user. Give the reason for a rule instead of citing a file that the contributor may not know.
- Routine merge prep needs no comment at all. A rebase, a changelog fix and a style fix are visible in the diff. Comment when the reader has to decide or react.
- Post review feedback as a real review with evidence, close replaced issues with a factual explanation, and correct wrong claims left in threads.
- Write the past comments of the user in the first person, and everyone else's in the third.
- When closing or declining on the merits, state the decision and the reason, then stop. Do not invite a new PR, and do not suggest the idea for a later version, since both reopen the discussion. When closing a stale PR that nobody rejected, a short line welcoming a fresh take is the right tone instead.
- Keep a factual tone, with findings and evidence. Do not apologize for a late review. Thank the author for their patience instead, and credit what they did well.
- Refer to earlier changes by their PR number, not by a commit sha. The number leads to the discussion.
- Follow the rule of the project on crediting AI tools. For example, symfony/symfony forbids any credit, while symfony/ai asks for the tool and the model in the table of the PR. The trailers of the contributor, such as `Assisted-by:`, stay.
- Use plain English. Most readers are not native speakers. Use common words, short sentences and one idea per sentence. Repeat the noun when a pronoun would make the reader look back. Avoid idioms, cultural references and rare vocabulary.

## Your own pull requests

- Read this skill and the rules of the project before writing the first line. Every requirement on a reviewed PR applies to yours.
- Re-derive the problem from the code, and reproduce it with a probe or a failing test before changing anything. A fix for a problem you never saw happen cannot be verified.
- Look for an open PR on the same topic before you start, and again right before you open yours.
- Keep the diff to what the request needs. Report what you find outside that scope, or send it as its own PR.
- Review your own diff as if someone else had written it, and fix what you find. Do not list known defects in the description.

## Reporting

- Lead with the verdict. Then list findings ranked by severity, each with its evidence. Evidence means what was run, on which state, and the exact failure text.
- Separate regressions from pre-existing gaps, and blockers from polish. Say which findings the merger must act on.
- State what was not covered as plainly as what was.
- In a batch, relay each verdict as soon as it arrives. When all reports are in, give a summary table with the verdict and the target branch of each PR.
- For the detailed pass, present one PR at a time and wait for a go-ahead, such as "next", before the following one. This lets fixes happen before moving on.

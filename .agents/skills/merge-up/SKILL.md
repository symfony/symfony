---
name: merge-up
description: >
  Cascade-merge maintained Symfony branches from oldest to newest (e.g.
  6.4 → 7.4 → 8.1 → 8.2). Use when the user says "merge branches",
  "merge up", "cascade merge", "sync branches", or "update branches".
---

# Symfony Branch Cascade Merge

Merges each maintained branch into the next one, from oldest to newest.

## Progress checklist

- [ ] Step 0: Pre-flight checks
- [ ] Step 1: Fetch maintained branches and pull them
- [ ] Step 2: Cascade merge loop

---

## Confirmation rule

Whenever the skill says **"Wait for confirmation"**, treat anything other than an
explicit affirmative as **no**. Stop and ask the user how to proceed.

---

## Step 0: Pre-flight checks

```bash
git status --porcelain --untracked-files=no
```

If any output, **stop**:
> "The working tree is not clean. Please commit or stash your changes first."

---

## Step 1: Fetch maintained branches and pull them

### 1a. Get the branch list

```bash
curl -s https://symfony.com/releases.json
```

Read `security_maintained_versions`, then `maintained_versions`. Both are sorted
oldest → newest (e.g. `["5.4", "6.4"]` and `["7.4", "8.1", "8.2", "8.3"]`). Store
the two lists, joined in that order, as `BRANCHES`. A branch that only gets security
fixes still gets CI fixes, so it stays in the cascade.

### 1b. Pull every branch

For each branch in `BRANCHES`:

```bash
git checkout <branch>
git pull --ff-only origin <branch>
```

Using `--ff-only` ensures local branches haven't diverged from origin. If the
pull fails, **stop** and report the error.

---

## Step 2: Cascade merge loop

For each consecutive pair `(SOURCE, TARGET)` in `BRANCHES`:

### 2a. Merge

```bash
git checkout <TARGET>
composer up
```

Read the merge-up notes of the incoming pull requests first. The bot copies the whole
pull request description into the merge commit, so these notes are already in the
local history. Many descriptions end with a "Merge-up to `<branch>`" paragraph. It
gives the properties to add, the style the target branch expects, or the resolved code:

```bash
git log --merges --format=%H <TARGET>..<SOURCE> \
  | xargs -I{} git log -1 --format=%B {} \
  | grep -inE 'merge(d| )?-?up|adapt|on [0-9]+\.[0-9]'
```

Prefer the resolution a note gives over an equivalent one of your own. The author
usually ran it on the target branch already, and a merge commit is the wrong place for
a refactor. A note also covers files that merge cleanly, which is why this runs before
the merge and not only when git reports a conflict.

Skip the pair when the SOURCE brings nothing but release commits, such as the version
bumps and changelog updates of a tag. They go up with the next real change:

```bash
git log --oneline --no-merges <TARGET>..<SOURCE>
```

```bash
git merge <SOURCE>
```

Three outcomes are possible:

- **Already up-to-date:** print "✓ `<TARGET>` already up-to-date with `<SOURCE>`"
  and skip to the next pair.
- **Clean merge (no conflicts):** git creates the merge commit automatically.
  Proceed directly to step 2c.
- **Conflicts:** proceed to step 2b.

### 2b. Resolve conflicts (only when git reports conflicts)

List conflicts:

```bash
git diff --name-only --diff-filter=U
```

Read each conflicted file, resolve it, then `git add` it. When all are resolved:

```bash
git commit --no-edit
```

#### Conflict resolution rules

| File pattern | Strategy |
|---|---|
| `CHANGELOG*.md` | Keep entries from both sides; newer branch entries on top |
| Version constants, `composer.json` branch aliases | Keep the TARGET branch value |
| `.github/workflows/*.yml`, CI config | Keep the TARGET value for branch-specific pins. A new job merged from SOURCE may carry SOURCE's `php-version` (its branch minimum); bump it to the TARGET's minimum (see `min_php_requirements` in releases.json) |
| Idiom the TARGET replaced (e.g. `unserialize(serialize())` - a deep-clone helper, logic extracted to a trait, a method/class removed) | Take the TARGET version; the SOURCE change is superseded. `git checkout --ours <file>` then re-apply any security option (e.g. `allowed_classes`) the TARGET's version happens to drop |
| File the TARGET deleted (modify/delete conflict) | Keep it deleted if the TARGET removed the feature (confirm with `git log <TARGET> -- <file>`); the SOURCE edit is moot. `git rm <file>` |
| Test using docblock metadata (`@dataProvider`, `@testWith`, `@group legacy`) | Convert to attributes (`#[DataProvider(...)]`, `#[TestWith([...])]`, `#[Group(...)]`) when the TARGET runs PHPUnit 10+ (7.4/8.x here); PHPUnit ignores *all* metadata in doc-comments, so the data sets are never passed and the test errors with "too few arguments" |
| Compat guard added by SOURCE (`class_exists()` / `method_exists()` fallback for a symbol that may be missing from an older sibling package) | Check whether the TARGET dropped it on purpose: `git log <TARGET> -S'<guard text>' -- <file>`. Symfony removes these in "Remove legacy code paths that rely on feature checks" style commits, so take SOURCE's new structure but leave the guard out |
| Both sides added a member at the same spot (no overlapping content, git just collapsed them onto a shared closing) | Keep both. Give each its own terminator: two `elseif` branches each need their own `return`/closing brace, and two methods each need their own `}`. Private methods go last, after all public ones |
| Code files | Merge logically based on context; when unsure, ask the user |

#### Resolving safely

- Resolve by hunk. `git checkout --ours <file>` or `--theirs` takes the whole file,
  and drops every change of the other side, conflicting or not. Use it only when one
  side must win entirely, as in the table above.
- When git prints `Resolved '<file>' using previous resolution`, rerere replayed an
  old resolution. It may come from a throwaway merge and drop the incoming side
  completely. Check `git diff MERGE_HEAD -- <file>` before staging, and restore the
  conflict with `git checkout -m -- <file>` when in doubt.
- After resolving a test file, run `php -l` on it and compare each test method with
  both sides. A resolution can keep the right methods and still lose lines inside them.
- Before committing, look for leftover markers in the staged files with
  `git grep --cached -nE '^(<<<<<<<|>>>>>>>)( |$)'`. Do not search for `=======`,
  because Markdown underlines headings with it.

#### Structural divergence across major versions

A newer major may have removed deprecated classes, attributes, or config formats,
such as `TaggedLocator` or XML DI config. It may also have raised the minimum PHP
version, or moved shared logic into a trait or a new utility class. When merging
across such a boundary:

- Remove test methods marked `@group legacy` / `#[Group('legacy')]` for deprecations
  the new major dropped. Also remove any test, fixture or import that references a
  removed symbol, since it fails with a fatal error on the TARGET.
- Each major raises the minimum PHP (min PHP per branch in releases.json
  `min_php_requirements`: 6.4=8.1, 7.4=8.2, 8.0=8.4). Some code from SOURCE
  branches on or polyfills a PHP below the minimum of the TARGET. Examples are
  `\PHP_VERSION_ID < ...` guards, or `function_exists()` / `class_exists()` fallbacks
  for symbols that are now always available. That code is dead on the TARGET and can
  be collapsed to the modern path. The TARGET usually dropped it already, so prefer
  its version. Clean up only where the old-PHP code of the SOURCE arrives in a place
  the TARGET had not simplified.
- Prefer the TARGET branch's approach for any refactored idiom.
- For a fast sanity check, look at how a *downstream* branch resolved the same files,
  and match it. That is a branch already past this divergence, such as 8.2 when
  resolving on 8.0.

#### Divergence a clean merge hides

Most of these produce no conflict at all. The merge succeeds and the tests fail, or
the TARGET keeps a bug the SOURCE fixed.

- **A config key the TARGET removed or deprecated.** A merged test builds a config
  array (`'annotations' => false`, `'profiler' => ['collect_serializer_data' => true]`)
  that the TARGET no longer accepts. The symptom is `Unrecognized option "x" under
  "framework"` with the valid list attached, or a deprecation the run reports as an
  issue. Drop the key: these are boilerplate, not what the test is about. Grep the
  whole merge diff for the key, since several merged tests usually set it.
- **A service the TARGET registers only on condition.** The TARGET may drop a service
  unless something uses it, such as the profiler or the test mode. A merged test that
  asserts on that service then fails with "You have requested a non-existent service".
  Do not assert on a stripped container. Build the container the way the sibling
  tests of the TARGET do, and keep the assertion intact.
- **A default the TARGET flipped.** SOURCE adds a code path behind a flag whose
  default the TARGET changed. The new path becomes the default on the TARGET and
  changes the output. Both sides merge cleanly and the assertions SOURCE wrote for the
  old path now fail. Confirm with `git log <TARGET> -S'<flag> = <value>'`, then adapt
  the expectations, capturing the real output from a run rather than guessing at it.
- **Code that only the TARGET has.** A merge brings only the changes of the SOURCE.
  When a change removes a pattern, such as an API or an idiom, the copies that exist
  only on the TARGET keep it. Examples are a file added on a newer branch, a sibling
  bridge, or code that moved into another component. `git grep` the TARGET for the
  old pattern after merging, and port the change. When the code moved into another
  component, move its test there too. Then raise the constraint in every
  `composer.json` whose tests load that code.

After resolving, show `git show --remerge-diff HEAD`. This command compares the merge
commit with the automatic merge of git, and shows exactly what was resolved or added
by hand. Use it to check a merge that someone else prepared, too. Wait for the user to
confirm the resolution looks correct before proceeding.

### 2c. Run tests for affected components

Extract component, bridge, and bundle names from changed files:

```bash
git diff --name-only HEAD~1..HEAD
```

Paths look like `src/Symfony/{Component,Bridge,Bundle}/<NAME>/...`. Deduplicate,
then run tests for each:

```bash
./phpunit src/Symfony/Component/<NAME>
./phpunit src/Symfony/Bridge/<NAME>
./phpunit src/Symfony/Bundle/<NAME>
```

For files under `src/Symfony/Contracts/`, run the single shared test suite:

```bash
./phpunit src/Symfony/Contracts
```

Ignore files outside these directories (root configs, `.github/`, etc.): they
don't have component-level test suites.

Read the whole summary line, not just the exit status. A suite can end with
`Tests: N, Failures: 1`, or abort on a `Fatal error` well before any `FAILURES!`
banner. ANSI colour codes sit in front of those words, so a check anchored to the
start of a line reports a red run as green.

If tests fail or report PHPUnit deprecations (the PHPUnit version may differ
between branches), first check whether the failure is pre-existing. Start with the
cheapest test. If the merge did not touch the failing area, the merge did not cause
the failure.

```bash
git diff --name-only HEAD~1..HEAD -- <path of the failing test or the code it covers>
```

Only when that is inconclusive, run the test on the TARGET before the merge
(`git checkout HEAD~1`, run, `git checkout <TARGET>`). Be careful with a CI
baseline as evidence. A branch tip that has not been pushed in a while keeps an old
green run. CI installs dependencies fresh on every run, so a release made in between
can turn a suite red with no commit to blame.

Only fix failures introduced by the merge:
1. Analyze and fix the code, including any PHPUnit deprecation notices.
2. Commit the fix: `[<ComponentName>] Fix merge conflict resolution`.
3. Re-run failing tests until green and deprecation-free.

Report any pre-existing failures to the user without attempting to fix them.

#### Failures a local run cannot show

Locally, every sibling `symfony/*` package resolves to the branch you are on, so
cross-component drift is invisible. CI's `high-deps` job installs the newest dev of
the other components, and `low-deps` installs the oldest version each `composer.json`
allows. There, merged tests can break even though the merge itself is sound:

- **An assertion pinned to another component's message.** A newer sibling appends to
  an exception message and an expectation that ended at the old last word stops
  matching. Assert the part that identifies the failure and leave the tail free, for
  example with `expectExceptionMessageMatches()`. Fix it on the oldest branch that has
  the test, so the cascade brings the fix up.
- **A test in the wrong component.** A test in component A can cover code of
  component B. It passes everywhere except on `low-deps`, where the `composer.json` of
  A allows a B too old to have the feature. Move the test to B rather
  than raising A's constraint or skipping the case; `low-deps` is what proves A's
  declared constraints are honest.
- **The tests of the previous branch.** On the newest branch, `high-deps` checks out
  the previous branch and runs its tests against the patched components. The failing
  file is the version of the previous branch, and the fix goes there.
- **A fix that a higher branch does not expect yet.** Before any merge-up, a fix on a
  lower branch can break a test of a higher branch through `low-deps`. That test still
  expects the old result.

Watch the CI of every pushed branch. Some assertions only fail on the CI runners,
such as console output that wraps because of a long path. Right after a cascade, a
lower branch can fail `high-deps` until the split of the next branch is published.
Rerun the job once it is.

### 2c-bis. Run the repo's static-analysis / hardening checks

This repository has custom static analysis in `.github/sa-tools/`, with PHPStan rules
and `check-hardening-tests.php`. The merge brings new rules into the TARGET, where
they now apply to the **own** code of the TARGET. Code of the newer branch can fail
rules that the SOURCE never had to satisfy. Run them:

```bash
php .github/sa-tools/check-hardening-tests.php
# and the custom PHPStan rules, as wired in .github/workflows/static-analysis.yml
```

Fix the branch-specific gaps (e.g. add `['allowed_classes' => …]` to a bare
`unserialize()`, add an `instanceof \Stringable` guard to a string-property
`__unserialize()`, or add the missing regression test). These gaps are not
*introduced* by the merge, but the merge makes the checks apply, so they must be
green before pushing. Confirm scope with the user before a large hardening pass.

Some findings are false positives that do not exist on a clean checkout or on CI.
Untracked nested `vendor/` directories cause them, and so does a missing PHP
extension, which falls back to a polyfill that may be outdated.

### 2d. Ask for confirmation before pushing

Fetch again first. When `origin/<TARGET>` moved, or a lower branch got new commits,
redo the merge on the new tip with the same resolution. Rerun the suites the new
commits touch, and say which branch moved.

Show:

```
Merge: <SOURCE> → <TARGET>
Affected: <component list>
Tests: all passing

Commits since origin/<TARGET>:
git log --oneline origin/<TARGET>..<TARGET>

Ready to push? (yes / no)
```

**Wait for confirmation.** The user may make changes themselves before confirming.

### 2e. Push and continue

```bash
git push origin <TARGET>
```

If the push fails, **stop** and report the error.

Print "✓ `<SOURCE>` → `<TARGET>` done." and continue to the next pair.

---

## Final summary

```
All merges complete:
  6.4 → 7.4  ✓
  7.4 → 8.0  ✓
  8.0 → 8.1  ✓
```

---

## Gotchas

- `CHANGELOG.md` conflicts are the most common; entries must be kept from both
  sides, never dropped.
- A merge can introduce test failures even without conflicts, because behavior
  from the older branch may be incompatible with newer code. Always run tests.
- A **clean (no-conflict) merge still needs verification**, not just a commit.
  Auto-merged test metadata (docblock or attribute), slot indices in security guards
  and CI version pins can each be wrong when git reports no conflict.
- Some components have slow test suites. Only run tests for components with
  changed files, not the entire project.
- A constraint the user states about the whole merge ("8.x stays on ext-redis 6")
  applies to the entire diff, not only to the conflicting files. Grep the whole diff
  for the concept and check every hit, including root `composer.json`, static-analysis
  baselines, and the bridges of other components. Auto-merged hunks are where a
  constraint like that gets lost silently.
- Resolving only the conflicted hunk of a file leaves the rest of it auto-merged.
  When the two sides restructured the same file, read the resolved file end to end
  before staging it. Otherwise the file can declare the same thing twice or lose a
  `return`.

## Recurring CI failures that are not yours

These recur across runs and are unrelated to any merge. Re-run the job to confirm
rather than investigating the component:

- Windows: `AmpHttpClientTest` idle timeouts on `localhost:8057`, and
  `RedisException: Redis server went away` in the Redis Messenger integration tests.
- Any job: composer aborting with `curl error 60 ... SSL certificate problem`.
- Any job: PHPUnit dying in `RecursiveDirectoryIterator` on a temporary
  `vendor/composer/<hash>` directory that vanished during the walk.
- Timing assertions that compare an elapsed duration against a bound
  (`Failed asserting that 0.0 is greater than 0`).

Before writing one off, check that the group meant to exclude the test is actually
excluded. A marker only takes effect if the job passes the matching `--exclude-group`.
On PHPUnit 10+, the marker must also be an attribute, not a doc-comment.

## Error handling

- **Never** force-push or rewrite history.
- **Never** use `--no-verify` on commits.
- **Never** `git add -A` (or `git add .`) while resolving. This command adds the
  untracked working files of the user to the merge commit. Stage the files you
  resolved, by name.
- **Never** `git reset` in the middle of a merge. It deletes `.git/MERGE_HEAD`, and the
  next commit records a single parent, which silently turns the merge into a squash.
- **Never** auto-recover from a failed `git push` or `git pull`. Stop and hand
  control back to the user.
- **Never** run a trial or probe merge with rerere enabled. Use
  `git -c rerere.enabled=false merge`, also for cherry-picks. The rerere cache is common
  to all worktrees, so a throwaway resolution would come back in the real merge-up.
- **Never** parallelize the cascade or run branches concurrently, for example with
  subagents. Each merge depends on the previous one and uses the same working tree.
  Run strictly oldest to newest, one at a time.

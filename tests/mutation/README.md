# Mutation testing

The unit tests and the code have one author, so a green suite says little by itself. This check asks the other
question: **when the code is wrong, does a test fail?**

Pest changes one detail of the code at a time (a *mutant*: `>` becomes `>=`, a call is removed, a `return` comes too
early) and runs the tests that execute that line. A mutant no test notices *survived*: the suite would let that wrong
answer through. The **score** is the share of mutants that were noticed. Code that no test runs counts against it.

## Run it

```bash
composer mutate                                                            # everything, about one minute on 8 cores
tests/mutation/run.sh --path=modules/yooedge/src/SourceGuard.php --min=0      # one class, while you write its tests
tests/mutation/run.sh --id=01612b013a4aa10d                                # one mutant again, by the id printed with it
```

It needs PHP with a coverage driver (pcov). Where PHP has none, the script starts itself again in a PHP 8.4 container
(`Dockerfile`, built on first use on top of the lab's WordPress image). The container gets a copy of the repo, no
network and no privileges: a mutant is this plugin with a fault put in, and one of them can write or delete files. CI
installs pcov itself (job *Mutation tests*) and needs no container.

Mutated: `modules/yooedge/src` (the core: which addresses are ours, the signature for R2, the guards, the counts, the setting) and
`modules/yooedge-wordpress/src/Updates.php` (the update notice). The entry files of both CMSs have unit tests with doubles
(`WordpressEntryTest`, `JoomlaMinimumTest`) and are tested against real sites (`tests/e2e/`), not here. YOOtheme's part of a
request is played by `tests/Support/YoothemeFakes.php`, a whole request by `tests/Support/Site.php`. A new path goes into
`paths` in `settings` **and** into `<source>` in `phpunit.xml`; without the second, every mutant in it counts as not covered.

## The number

`min` in `settings` (beside `run.sh`) is the lowest score a run may have; below it the command fails. It only moves up:
raise it when the score has risen by a whole percent.

| Run | Mutants | Noticed | Survived | Not covered | Score |
|---|---|---|---|---|---|
| 2026-12-31, first | 1897 | 1209 | 343 | 345 | 63.73 % |
| 2026-12-31, with a whole request, the operations, the settings and the published signature of AWS | 1899 | 1687 | 136 | 76 | 88.84 % |

## When the score falls

A change came in without a test that would notice it going wrong.

1. Read the list above the score: every survivor has its file and line, the change that was made, and an id.
2. For each one in the code you changed, write the test that fails with that change. Compare whole results (`toBe`):
   a `toContain` lets output through that is wrong beside the match.
3. A mutant that no input can tell from the code is *equivalent*. Add it to the groups below, with the reason.
4. Never lower `min` to get a push through. If the score fell because code was removed, say so in the commit.

## Survivors that stay

**Not covered, 76.** All but five on lines PHP does not execute: constants, property defaults, the default of a parameter. Pest reports a
mutant there as not covered whatever the tests do. What they hold is tested through the code that reads them: 100 MB and one
byte more, 100 megapixels, 20 MB per upload, ten files, the pause of 300 seconds, each name of a setting, each place of a crop.
The five: `fastcgi_finish_request()` and `litespeed_finish_request()` exist on those servers only, and a `return` in `Urls`
that WordPress's function stands behind, and a cached picture PHP may not read (two), which no test can make for root, as `act` runs.

**Survived, 136.** Read one by one on 2026-12-31. None changes which address a picture gets, what is signed, or what is refused:

| Kind | Mutants |
|---|---|
| A default nobody can see: `?? ''` → `?? 'PEST Mutator was here!'`, then read as a number, a hash or a fixed word | 23 |
| Limits one off that mean the same or are only the length of a pause in the log (299 or 301 seconds), of a time-out (4 or 6 seconds), of a clipped text | 39 |
| A cast that changes nothing: the value has that type already, or becomes text anyway | 17 |
| `true` ↔ `false` where only the keys are read, or a file that cannot vanish between two lines | 14 |
| The sentences under the setting: the text itself is not tested, that it is there is | 15 |
| Locks, `fflush()`, `fclose()`, `ignore_user_abort()`: only two requests at the same moment could tell | 6 |
| The rest: a `return` before code that comes to the same end, a slash cut twice, a type check before another one | 22 |

## Traps

- **Never pass `--processes`.** Pest hands it to the run of every mutant, PHPUnit refuses the unknown option, and a run
  that fails counts as a mutant noticed: 100 % of the covered code, meaning nothing. `--parallel` alone uses the CPUs
  the process may use.
- **Every test file must run alone.** `--parallel` gives each file its own process; a class or function defined in
  another test file is not there. Helpers shared by test files are in `tests/Support/`.
- **`composer mutate` has no time limit** (Composer stops other scripts after 300 seconds).
- Ids change with the path of the repo and with every edit of the file: they are good for one sitting.

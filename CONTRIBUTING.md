# Contributing to Lumos

Thank you for helping. This file covers the process. How the code is laid out
and how to run it are in [AGENTS.md](AGENTS.md) and
[Local development](docs/developers/index.md).

## Before you start

- For anything larger than a small fix, open an issue first and agree the
  approach. It saves rework on both sides.
- Contributions are accepted under the
  [GNU General Public License, version 2 or later](LICENSE): by submitting a
  change you agree it is licensed on the same terms as the rest of the project.

## Branches and commits

Work on a short-lived branch from `staging` and open the pull request into
`staging`. `main` receives `staging` when a release is cut. Pull requests are
merged with a merge commit.

- Branch: `<type>/<short-description>`, for example `fix/menu-order`.
- Commit subject and pull request title: `<type>(<scope>): <summary>`,
  lowercase, imperative, at most 72 characters, no full stop at the end.
- Types: `feat` `fix` `docs` `style` `refactor` `perf` `test` `build` `ci`
  `chore` `revert`.
- No AI attribution. Using a tool is fine; crediting it in a commit, pull
  request or comment is not. You are the author.

## Before opening a pull request

- [ ] The checks in AGENTS.md ("Run tests") pass on your machine.
- [ ] New logic has a test.
- [ ] New interface strings are in English in the code and translated in
      `public/lang/pl.php`.
- [ ] A schema change is a new migration; merged migrations are untouched.
- [ ] Behaviour that changed is described in `docs/` in the same pull request.

## Security

Never report a vulnerability in an issue. See [SECURITY.md](SECURITY.md).

# Contributing

Thanks for helping improve Second Shift.

## Questions and ideas

Use [GitHub Discussions](https://github.com/bmtrnavsky/second-shift/discussions) for setup questions, ideas, and show and tell. Keep Issues for bugs and concrete feature requests.

## Issues

For a bug, include the plugin version, WordPress and PHP versions, what you ran, what happened, and what you expected. Remove passwords, tokens, and private site data.

For security problems, do not open a public issue. Use the repository's Security tab as described in SECURITY.md.

## Pull requests

Keep changes small and focused. Describe the problem and the behavior after the change. Add or update tests for behavior changes and run the tests before opening the PR:

```bash
cd phpwasm
npm ci
npm test
```

The full run takes about five minutes. GitHub runs the same tests on every pull request.

By contributing, you agree your contribution is licensed under GPL-2.0-or-later, the same license as the project.

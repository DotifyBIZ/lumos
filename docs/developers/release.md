# Release


Set `App::VERSION` in `public/src/App.php`, merge to `main`, then tag that
commit `v` and the version (`v0.2.0`) and push the tag. The Release workflow
checks the tag against `App::VERSION`, packs `public/`, `LICENSE` and
`README.md` into `lumos-<version>.zip` and publishes it as a GitHub release.
Sites find it with "Check for updates".

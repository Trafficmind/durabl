# Durabl

Durabl is a security plugin for WordPress: a WAF (web application firewall), a
malware scanner and traffic analytics, connected to the Trafficmind platform.

This repository publishes the source code of every released version of Durabl.
Each version is one commit with the tag `v<version>`; this tree is version
1.0.0-rc.9.

## This repository is a mirror

Durabl is developed in a private repository. When a version is released, its
source code is published here as one commit, and the tree of that commit replaces
the previous one as a whole. Pull requests opened here are not merged. To report a
security vulnerability, see [SECURITY.md](SECURITY.md).

## Getting the plugin

Download `durabl-<version>.zip` from the
[Releases](https://github.com/Trafficmind/durabl/releases) page and install it in
WordPress under Plugins → Add New Plugin → Upload Plugin. Each release also
carries `durabl-<version>.sha256`, `SHA256SUMS` and `durabl-<version>.buildinfo`,
so you can verify the download before you install it:

```bash
sha256sum -c durabl-<version>.sha256
```

## What the tree contains

The tree is the `durabl` plugin directory exactly as the release ZIP ships it,
with two differences:

- `frontend/build/`, the compiled admin interface, is not in the tree. The
  `frontend/` directory holds the source code of the admin interface (a React
  application) and its build configuration instead.
- `README.md`, `SECURITY.md` and `LICENSE` describe this repository and are not
  part of the plugin.

## Rebuilding the admin interface

The admin interface needs Node.js 24 and npm to build:

```bash
cd frontend
npm ci
npm run build
```

The build writes `frontend/build/` and the minified scripts in `assets/js/`
(`*.min.js`).

## License

Durabl is free software, released under the GNU General Public License, version 2
or any later version (GPL-2.0-or-later). The full text is in `LICENSE`, and the
plugin's own notice is in `license.txt`. The third-party components that Durabl
bundles, with their licences, are listed in `CREDITS.txt`.

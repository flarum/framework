<p align="center">

[![Flarum 2.1: your forum, connected](https://raw.githubusercontent.com/flarum/framework/2.x/.github/assets/flarum-2.1-banner.png)](https://flarum.org/)

</p>

<p align="center">

[![Backend Tests](https://github.com/flarum/framework/actions/workflows/backend.yml/badge.svg)](https://github.com/flarum/framework/actions/workflows/backend.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/flarum/core)](https://packagist.org/packages/flarum/core)
[![Latest Version](https://img.shields.io/github/v/release/flarum/core?sort=semver)](https://packagist.org/packages/flarum/core)
[![License](https://img.shields.io/packagist/l/flarum/core)](https://packagist.org/packages/flarum/core)
[![StyleCI](https://github.styleci.io/repos/28257573/shield?style=flat)](https://github.styleci.io/repos/28257573)

</p>

## About Flarum

**[Flarum](https://flarum.org/) is a delightfully simple discussion platform for your website.** It's fast and easy to use, with all the features you need to run a successful community. It is designed to be:

* **Fast and simple.** No clutter, no bloat, no complex dependencies. Flarum is built with PHP so it’s quick and easy to deploy. The interface is powered by Mithril, a performant JavaScript framework with a tiny footprint.

* **Beautiful and responsive.** This is forum software for humans. Flarum is carefully designed to be consistent and intuitive across platforms, out-of-the-box.

* **Powerful and extensible.** Customize, extend, and integrate Flarum to suit your community. Flarum’s architecture is amazingly flexible, with a powerful Extension API.

![Screenshot of a Flarum instance, showing multiple discussions and tags.](https://flarum.org/assets/img/home-screenshot-new.png)

## Installation

This repository contains Flarum's core code. If you want to set up a forum, visit the [Flarum skeleton repository](https://github.com/flarum/flarum). For support, refer to the [documentation](https://docs.flarum.org/), and ask questions on [Flarum Discuss](https://discuss.flarum.org/) (our community forum).

## Languages

Choose your forum's default language in **Administration → Basics → Default language**. Missing translations use the selected language's parents first, then the forum's default language and its parents, and finally English. For example, a French user on a forum whose default is Swiss German (`de-CH`) gets French translations where available, then Swiss German, German, and English. Changing the default language updates translation bundles on the next page load; a manual cache clear is not needed.

## Contributing

Thank you for considering contributing to Flarum! Please read the **[Contributing guide](https://docs.flarum.org/contributing)** to learn how you can help.

## Security Vulnerabilities

If you discover a security vulnerability in Flarum or one of its bundled extensions, please [report it privately on GitHub](https://github.com/flarum/framework/security/advisories/new). If you can't use GitHub, send an e-mail to [security@flarum.org](mailto:security@flarum.org). All security vulnerabilities will be promptly addressed. More details can be found in our [security policy](https://github.com/flarum/framework/security/policy).

## License

Flarum is open-source software licensed under the [MIT License](https://github.com/flarum/flarum/blob/master/LICENSE).


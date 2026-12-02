# Third-party notices

## Software License Manager

- Original authors: Tips and Tricks HQ and contributors, including Ruhul Amin.
- Upstream: https://github.com/Arsenal21/software-license-manager
- Historical public fork: https://github.com/fdavidsen/software-license-manager (reference only).
- Bundled base version: 4.5.3.
- Declared license: GNU General Public License, version 2 or later (GPL-2.0-or-later). See [GPL version 2](software-license-manager/LICENSE.txt).
- Project information: https://www.tipsandtricks-hq.com/software-license-manager-plugin-for-wordpress

The bundled `software-license-manager/` directory is FD Code Studio’s customized historical engine. The upstream project supplies the license database, core API, administrative interface and commerce integrations. The historical customization added extension hooks for the FCoS integration. The 2026 revision retains those contracts, adds post-operation synchronization hooks and improves request validation, database consistency, authentication, logging and administrative handling. Modified PHP files carry dated modification notices. The original upstream plugin metadata, copyright notices and changelog are retained. The corresponding modified engine source is included in this repository.

## jQuery UI stylesheet

- Component: `software-license-manager/css/jquery-ui.css`, jQuery UI 1.11.0.
- Copyright 2014 jQuery Foundation and other contributors.
- License: MIT, as declared in the original stylesheet header. See [MIT notice](software-license-manager/LICENSE-jquery-ui.txt).
- Project: https://jqueryui.com/

The original stylesheet and its copyright header are preserved unchanged. jQuery and related scripts provided by WordPress are not bundled separately.

## Custom extension and companion project

The `fcos-license-manager/` directory contains the custom FD Code Studio extension, originally implemented in 2022. The companion [Winter Glow Theme](https://github.com/fredericxml/winterglow-theme) is maintained separately. This notice does not assert a new license grant for the custom extension. Confirm applicable distribution terms and GPL compatibility before redistribution of the combined system.

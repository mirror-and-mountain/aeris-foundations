# Aeris portal styles

All portal styling is written with [Tailwind CSS v4](https://tailwindcss.com) and
compiled from `app.css` into `public/css/aeris.css`.

```bash
npm run build:css   # compile once
npm run watch:css   # recompile on change
npm run build       # CSS and the JavaScript bundle
```

Views use short semantic classes (`.card`, `.button`, `.data-table`, ...). Each
class is defined once, in the file named below, using Tailwind utilities
through `@apply` and the design tokens.

Use `.form-actions` for buttons below form fields: it provides the top spacing
and resets margins on its buttons. Use `.action-bar` for compact inline or table
actions, not as a form footer. Text-only cards need only the paragraph's normal
spacing before an action; avoid stacking that with the form-button top margin.
Table cells and row actions are top-aligned. Table icon actions keep their full
click target but align the icon to its top; icons outside tables remain centred.
Do not add middle alignment or remove cell padding for action columns.
Help text directly below a field follows its width. Use `.field-help` when help
text is separated from its field by other elements.

## Where to find a style

| Looking for | File |
| --- | --- |
| Colours, radii, shadows, fonts, animations | `theme/tokens.css` |
| Light palette / dark palette | `theme/light.css` / `theme/dark.css` |
| Heading, paragraph, list, link and code defaults | `theme/base.css` |
| Page frame and spacing | `layout/shell.css` |
| Sticky header, theme toggle, account menu | `layout/header.css` |
| Sticky sidebar and navigation links | `layout/sidebar.css` |
| `.button`, `.button-secondary`, `.button-danger`, `.button-ghost` | `components/button.css` |
| `.card`, `.card-header`, `.card-footer`, `.stat-card`, `.card-grid`, `.definition-list` | `components/card.css` |
| Inputs, selects, checkboxes, `.form-field`, `.form-section`, `.form-grid`, `.filter-bar`, `.field-error` | `components/form.css` |
| `.table-scroll`, `.data-table` | `components/table.css` |
| `.status` badges | `components/badge.css` |
| `.notice` (`.success`, `.warning`, `.error`), `.page-notice` | `components/notice.css` |
| `.dialog`, `.dialog-sm`, `.dialog-md`, `.dialog-lg` | `components/dialog.css` |
| Contextual-help drawer | `components/drawer.css` |
| `.action-bar`, `.icon-action`, `.action-menu` | `components/menu.css` |
| `.section-nav` tabs, `.section-intro` tab definition | `components/tabs.css` |
| `.section-subnav` secondary tabs | `components/tabs.css` |
| `.spinner`, `.progress-track` | `components/loader.css` |
| Disclosure headings and operation-review sections | `components/details.css` |
| Development theme editor connections and actions | `pages/theme-editor.css` |
| Sign-in pages | `pages/auth.css` |
| Site, environment, resource, sync, organisation and integration pages | `pages/*.css` |

## Colours and dark mode

Components never hard-code colours. They use semantic utilities generated from
`theme/tokens.css` (`bg-surface`, `text-fg-muted`, `border-line`,
`bg-primary`, `text-danger`, ...). The values behind them are CSS variables
declared in `theme/light.css` (`:root`) and `theme/dark.css` (`.dark`), so a
component restyles itself for both themes without any `dark:` variants.

To rebrand the portal, change `--aeris-primary` and its related variables in the
two palette files. To add a one-off dark-mode tweak in markup, use the `dark:`
variant: it is bound to the `.dark` class on `<html>`.

The header toggle stores the choice (`system`, `light` or `dark`) in
`localStorage` under `aeris-theme`. `system`, the default, follows the device
setting. `resources/js/theme.js` owns that behaviour and
`resources/views/layouts/partials/theme-init.blade.php` applies it before the
first paint.

## Adding a component

1. Create `components/<name>.css` and wrap the rules in `@layer components`.
2. Import it from `app.css`.
3. Colour it with the semantic tokens only.

Tailwind only generates utilities that it finds in `resources/views` and
`resources/js`. When a host application ships its own views, add the path to
its own stylesheet with `@source`.

Composer extensions can reuse `<x-aeris::card>`, `<x-aeris::table>`,
`<x-aeris::icon-action>` and `<x-aeris::form>` without introducing their own
component styles. Lists use tables and labelled icon actions; primary form
submissions retain clear text labels. Keep extra CSS in component/page files
and JavaScript in imported modules. Namespaced views can use the layout's
`styles` and `scripts` stacks for their own published assets.

## Using a custom stylesheet in a host application

The portal layout loads `config('aeris.stylesheet')`. Leave it empty to use the
published `vendor/aeris/css/aeris.css`, or point it at a host-built file that
imports this tree:

```css
@import '../../vendor/mirror-and-mountain/aeris-foundations/resources/css/app.css';
@source '../views';
@import './overrides.css';
```

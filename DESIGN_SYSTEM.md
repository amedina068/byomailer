# BYOMailer Design System: "Infrastructure-Grade UI"

The BYOMailer dashboard looks like an infrastructure tool, for example a monitoring or a deployment dashboard. It shows technical precision, cost transparency and a developer-first attitude. It must not look like a stock shadcn/ui app.

The main content area is light by default. The sidebar is always dark (`#111114`). The dark sidebar is the brand anchor. The light content area matches the white background of the email editor.

A user can select Light, Dark or System on `/settings/appearance`. System follows the OS setting and is the default. The Dark theme continues the sidebar: near-black surfaces, light text and the lime accent `#C8FF00`. The email canvas in the editor and in the previews stays white in both themes, because the email is white.

This file is the short reference. [STYLE_GUIDE.md](STYLE_GUIDE.md) is the full implementation spec, with the exact sizes of each component. If the two files disagree on a color value, `resources/css/app.css` is correct.

## Voice

Short, exact and technical. A label names the thing or the action: "Connect AWS", "Add a domain", "Read the guide". A description gives the fact and the next step.

- Show numbers, costs and states. Do not hide them behind adjectives.
- No mascots, no jokes, no celebration text.
- Do not add an "AI" label unless the feature uses AI.
- The look must not remind a user of Mailchimp (illustrations, playful roundness) or Kit (lifestyle minimalism, serif fonts).

## Color

The tokens are CSS variables on `:root` (light) and `.dark` (dark) in `resources/css/app.css`. Use them through `var(--bm-*)`, for example `style="background-color: var(--bm-surface)"` or `bg-[var(--bm-surface)]`.

| Token | Light | Dark | Role |
|-------|-------|------|------|
| `--bm-base` | `#F4F4F6` | `#0A0A0B` | Page background |
| `--bm-surface` | `#FFFFFF` | `#131316` | Cards, panels, tables |
| `--bm-surface-2` | `#F9F9FB` | `#1A1A1E` | Nested surfaces, table headers, row hover |
| `--bm-elevated` | `#EFEFF2` | `#222227` | Hover and pressed states |
| `--bm-border` | `#E0E0E6` | `#2A2A30` | Default border |
| `--bm-border-hover` | `#CCCCDD` | `#3E3E48` | Border on hover |
| `--bm-border-strong` | `#D0D0DA` | `#34343C` | Table headers, strong dividers |
| `--bm-accent` | `#4A7A00` | `#C8FF00` | Primary action, links, focus ring, active sidebar bar |
| `--bm-accent-hover` | `#3D6600` | `#B4E600` | Primary action on hover |
| `--bm-accent-text` | `#FFFFFF` | `#0A0A0B` | Text on the accent color |
| `--bm-accent-bright` | `#6AAF00` | `#C8FF00` | Badges and highlights, and the accent on the dark sidebar |
| `--bm-accent-dim`, `--bm-accent-border` | `rgba(74, 122, 0, 0.06)`, `rgba(74, 122, 0, 0.12)` | `rgba(200, 255, 0, 0.08)`, `rgba(200, 255, 0, 0.18)` | Accent tint, and the hairline border of accent chips |
| `--bm-success` / `-light` | `#177941` / `#E8F5EE` | `#3DD68C` / `#0F2A1C` | Sent, delivered, passed checks, the cost banner |
| `--bm-error` / `-light` | `#C92C2C` / `#FDF0F0` | `#FF7A7A` / `#2E1515` | Bounced, failed, destructive actions |
| `--bm-warning` / `-light` | `#915F00` / `#FFF8EB` | `#F0B54A` / `#2E2410` | Scheduled, pending |
| `--bm-info` / `-light` | `#2461E6` / `#EFF4FF` | `#7AB0FF` / `#14223D` | Active, new subscribers |
| `--bm-text-1` | `#111118` | `#ECECEC` | Headings, values |
| `--bm-text-2` | `#555566` | `#A8A8B4` | Body text, descriptions |
| `--bm-text-3` | `#626273` | `#9898A4` | Labels, hints |
| `--bm-text-4` | `#6E6E80` | `#8C8C98` | Dates, counts, icons, disabled text |
| `--bm-sidebar` | `#111114` | Same | Sidebar background |
| `--bm-sidebar-surface` | `#1A1A1E` | Same | Surfaces in the sidebar |
| `--bm-sidebar-border` | `#2A2A30` | Same | Sidebar borders |
| `--bm-sidebar-text-1` / `-2` / `-3` | `#ECECEC` / `#888888` / `#828282` | Same | Sidebar text levels. Each keeps 4.5:1 on the sidebar background |

Each semantic color also has a `-dim` token with a low alpha, for example `--bm-error-dim`.

**Rules**

- The sidebar uses only the `--bm-sidebar-*` tokens and `--bm-accent-bright`. It never uses the light content tokens.
- The shadcn-vue variables (`--background`, `--primary`, `--border`, `--ring` and more) use the same values. In the light theme, `--primary` and `--ring` are `#4A7A00` and `--destructive` is `#C92C2C`. In the dark theme, `--primary` and `--ring` are `#C8FF00` and `--destructive` is `#FF6B6B`.
- `:root, .light` in `app.css` holds the light values. `.dark` holds the dark values. The appearance setting puts the `dark` class on `<html>`. The server also adds it from the `appearance` cookie, so the first paint has the correct theme.
- Each color token of the light theme must have a dark value. Radius, fonts and the sidebar tokens are the same in both themes. `resources/js/__tests__/darkTheme.test.ts` makes sure of this.
- The `dark:` variant of Tailwind follows the `dark` class, not the OS setting.
- A page with a fixed light palette puts the `light` class on its root element. The public preference center does this.
- `--bm-text-3` and `--bm-text-4` keep a contrast of 4.5:1 on `--bm-base` in the light theme. In the dark theme, all text and status colors keep 4.5:1 on each dark surface. Do not make them lighter in light, or darker in dark.
- A status badge uses its semantic color as text and its `-light` token as background.

## Typography

`resources/views/app.blade.php` loads two families. General Sans comes from Fontshare. JetBrains Mono comes from Google Fonts.

| Family | Token | Use |
|--------|-------|-----|
| General Sans 400 to 700 | `--bm-font-sans`, Tailwind `font-sans` | Headings, body text, labels, buttons |
| JetBrains Mono 400 to 700 | `--bm-font-mono`, Tailwind `font-mono` | Every number, status badges, IDs, API keys, code, dates |

**Rules**

- Show every number in JetBrains Mono: counts, rates, costs, dates and IDs.
- Headings use weight 600 or 700. Body text uses weight 400 or 500.
- Small uppercase labels (10px, weight 600, letter spacing 1px, `--bm-text-3`) name metric cards and table columns.
- Do not use Inter, Geist, Roboto or `system-ui` as the primary font.

## Shape & Depth

- **Radius:** `--bm-radius-sm` is 3px (badges). `--bm-radius` is 4px (buttons, inputs, metric cards). `--bm-radius-md` is 6px (panels and cards). 6px is the maximum in the whole UI.
- In Tailwind, `--radius` is `0.375rem`. As a result, `rounded-lg` is 6px, `rounded-md` is 4px and `rounded-sm` is 2px.
- **Borders:** 1px solid `--bm-border`. On hover, a card changes only its border color to `--bm-border-hover`.
- **Shadows:** soft and small. Each card and panel has `--bm-shadow-xs` (`0 1px 2px rgba(0, 0, 0, 0.04)`). `--bm-shadow-sm`, `--bm-shadow` and `--bm-shadow-lg` give more depth for hover, menus and dialogs.
- **Tables:** horizontal borders only. No vertical borders between columns.

## Icons

Use Phosphor icons from `@phosphor-icons/vue`, for example `PhEnvelopeSimple` and `PhTrendUp`. The default weight is `regular`. Use `bold` or `fill` only for a small accent.

Some older components still import `lucide-vue-next`. Do not add Lucide or Heroicons to new code. When you change an old component, move its icons to Phosphor.

## Components

The base components are shadcn-vue components in `resources/js/components/ui`: alert, avatar, badge, breadcrumb, button, card, checkbox, collapsible, confirm-dialog, dialog, dropdown-menu, input, input-otp, label, navigation-menu, progress, separator, sheet, sidebar, skeleton, slider, spinner, switch and tooltip. They read the shadcn-vue variables, so they get the BYOMailer colors.

| Component | Key rules |
|-----------|-----------|
| Primary button | `--bm-accent` background, `--bm-accent-text` text, weight 600, no gradient |
| Secondary button | Transparent, 1px `--bm-border`, `--bm-text-2` text |
| Danger button | `--bm-error-dim` background, `--bm-error` text |
| Metric card | `--bm-surface`, 1px border, 4px radius, `--bm-shadow-xs`, uppercase label, JetBrains Mono value |
| Panel | `--bm-surface`, 1px border, 6px radius, `--bm-shadow-xs`, optional header with a bottom border |
| Status badge | JetBrains Mono, 3px radius, a 5px dot in the text color |
| Empty state | 1px dashed border, a short message and a command or code sample. No illustrations. |
| Copy button | `PhCopy` in `--bm-text-4`. After a copy, it shows a check in `--bm-success` for 1.5 seconds. |
| Cost banner | `--bm-success-light` background. It shows the SES cost of the month in JetBrains Mono. |
| Skeleton | Shows while a deferred Inertia prop loads. |

The dashboard shows the SES setup steps first (`components/dashboard/SesSetupSteps.vue`). Each step shows its state: done, current or to do.

The HTTP error pages (`resources/views/errors/`) load no build assets. `errors/layout.blade.php` copies the light and the dark token values that it needs into an inline `<style>`. If you change a token in `app.css`, change it there too. The error pages follow the appearance setting, as `app.blade.php` does, and load the app fonts.

## Spacing & Layout

- The sidebar is fixed on the left. The active sidebar item has a 3px wide, 16px tall accent bar.
- The content area scrolls. STYLE_GUIDE.md gives 24px by 28px of padding.
- Metric cards sit in a 4-column grid with a 12px gap.
- Under the metrics, a wide column holds charts and tables. A narrow column holds the activity feed and the domain health.
- Transitions are 100 to 150 ms with `ease`. A staggered fade-in of 0.3 s can show the dashboard cards on page load.

## Banned

- Border radius more than 6px.
- A gradient fill on a button, card, surface or text. The marketing pages can use the `.bm-soft-grid` texture and mask fades only.
- Illustrations, mascots or cartoons in empty states.
- Confetti, bounce or spring animations.
- A light sidebar, in either theme.
- Lucide or Heroicons in new code.
- Inter, Geist, Roboto or `system-ui` as the primary font.
- Numbers in General Sans.
- Vertical borders in tables.

/**
 * Tailwind build config. Replaces the cdn.tailwindcss.com Play CDN (not for production).
 * JIT scans every .php view for literal class names and emits only what is used to
 * public/assets/vendor/app.css.  Rebuild after changing markup or tokens: npm run build:css
 *
 * The semantic colour tokens, fonts and shadows live in the shared design preset (bizlq/core,
 * ../core/design/tailwind.preset.js). They map to the CSS custom properties defined in
 * resources/tailwind.css (the single source of truth). Use bg-primary / text-ink-2 /
 * border-line / bg-success-bg text-success-fg / bg-shell, etc. Never hardcode a raw color.
 * The default Tailwind palette (slate, blue, ...) stays available too, so pages not yet
 * migrated keep rendering during the sweep.
 */
module.exports = {
  presets: [require('../core/design/tailwind.preset.js')],
  content: [
    './public/**/*.php',
    './src/**/*.php',
    './frontend/**/*.php',
    '../core/views/**/*.php',
    './public/assets/js/**/*.js',
  ],
};

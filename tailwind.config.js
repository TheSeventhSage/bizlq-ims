/**
 * Tailwind build config (Phase 10). Replaces the cdn.tailwindcss.com Play CDN, which is explicitly
 * not for production. The JIT scans every .php view for class names (all classes in this codebase are
 * literal strings, so nothing needs a safelist) and emits only what is used to public/assets/vendor/app.css.
 *
 * Rebuild after changing markup:  npm run build:css
 */
module.exports = {
  content: [
    './public/**/*.php',
    './src/**/*.php',
  ],
  theme: {
    extend: {},
  },
  plugins: [],
};

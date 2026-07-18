/**
 * Tailwind build config. Replaces the cdn.tailwindcss.com Play CDN (not for production).
 * JIT scans every .php view for literal class names and emits only what is used to
 * public/assets/vendor/app.css.  Rebuild after changing markup or tokens: npm run build:css
 *
 * COLOR: semantic tokens below map to the CSS custom properties defined in
 * resources/tailwind.css (the single source of truth). Use bg-primary / text-ink-2 /
 * border-line / bg-success-bg text-success-fg / bg-shell, etc. Never hardcode a raw color.
 * The default Tailwind palette (slate, blue, ...) stays available too, so pages not yet
 * migrated keep rendering during the sweep.
 */
module.exports = {
  darkMode: ['selector', '[data-theme="dark"]'],
  content: [
    './public/**/*.php',
    './src/**/*.php',
  ],
  theme: {
    extend: {
      colors: {
        canvas: 'var(--canvas)',
        surface: {
          DEFAULT: 'var(--surface)',
          2: 'var(--surface-2)',
          3: 'var(--surface-3)',
        },
        ink: {
          DEFAULT: 'var(--text)',
          2: 'var(--text-2)',
          3: 'var(--text-3)',
        },
        line: {
          DEFAULT: 'var(--border)',
          2: 'var(--border-2)',
        },
        primary: {
          DEFAULT: 'var(--primary)',
          strong: 'var(--primary-strong)',
          soft: 'var(--primary-soft)',
          border: 'var(--primary-border)',
          fg: 'var(--on-primary)',
        },
        secondary: {
          DEFAULT: 'var(--secondary)',
          strong: 'var(--secondary-strong)',
          soft: 'var(--secondary-soft)',
          border: 'var(--secondary-border)',
          fg: 'var(--on-secondary)',
        },
        shell: {
          DEFAULT: 'var(--shell)',
          2: 'var(--shell-2)',
          line: 'var(--shell-line)',
          fg: 'var(--on-shell)',
          muted: 'var(--on-shell-muted)',
        },
        success: {
          DEFAULT: 'var(--success)',
          fg: 'var(--success-fg)',
          bg: 'var(--success-bg)',
          border: 'var(--success-border)',
        },
        warning: {
          DEFAULT: 'var(--warning)',
          fg: 'var(--warning-fg)',
          bg: 'var(--warning-bg)',
          border: 'var(--warning-border)',
        },
        danger: {
          DEFAULT: 'var(--danger)',
          fg: 'var(--danger-fg)',
          bg: 'var(--danger-bg)',
          border: 'var(--danger-border)',
        },
        info: {
          DEFAULT: 'var(--info)',
          fg: 'var(--info-fg)',
          bg: 'var(--info-bg)',
          border: 'var(--info-border)',
        },
      },
      fontFamily: {
        sans: ['"Hanken Grotesk"', 'ui-sans-serif', 'system-ui', '-apple-system', '"Segoe UI"', 'Roboto', 'Helvetica', 'Arial', 'sans-serif'],
        display: ['"Hanken Grotesk"', 'ui-sans-serif', 'system-ui', '-apple-system', '"Segoe UI"', 'Roboto', 'sans-serif'],
        mono: ['"JetBrains Mono"', 'ui-monospace', '"SF Mono"', 'Menlo', 'Consolas', 'monospace'],
      },
      boxShadow: {
        sm: 'var(--shadow-sm)',
        md: 'var(--shadow-md)',
        lg: 'var(--shadow-lg)',
      },
    },
  },
  plugins: [],
};

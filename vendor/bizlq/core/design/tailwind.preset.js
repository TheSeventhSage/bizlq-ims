/**
 * BIZLQ design preset: the semantic colour tokens, fonts and shadows shared by every BIZLQ app (IMS,
 * Customers, and later the rest). Colours map to the CSS custom properties each app defines in its own
 * resources/tailwind.css, so the apps look like siblings but each can set its own --primary and --shell.
 *
 * An app's tailwind.config.js:
 *     module.exports = {
 *       presets: [require('./vendor/bizlq/core/design/tailwind.preset.js')],
 *       content: [ the app's .php view folders ],
 *     };
 */
module.exports = {
  darkMode: ['selector', '[data-theme="dark"]'],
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

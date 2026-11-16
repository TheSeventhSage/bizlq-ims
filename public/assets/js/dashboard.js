(function () {
  'use strict';
  var el = document.getElementById('dash-chart');
  if (!el || !window.Chart) return;
  var d = JSON.parse(el.getAttribute('data-chart'));
  var css = getComputedStyle(document.documentElement);
  var tok = function (n, f) { return (css.getPropertyValue(n) || f).trim(); };
  var primary = tok('--primary', '#0E9F6E'), warn = tok('--warning', '#D9820A'), second = tok('--secondary', '#4B45E0');
  var text = tok('--text-3', '#7A7F91'), grid = tok('--border', '#E4E7EF');
  var compact = new Intl.NumberFormat('en-NG', { notation: 'compact', maximumFractionDigits: 1 });
  var full = function (v) { return (v < 0 ? '-' : '') + d.symbol + Math.abs(v).toLocaleString('en-NG', { maximumFractionDigits: 2 }); };
  var still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
  Chart.defaults.font.size = 13;

  var options = {
    responsive: true,
    maintainAspectRatio: false,
    animation: still ? false : { duration: 600, easing: 'easeOutCubic' },
    interaction: { mode: 'index', intersect: false },
    plugins: {
      legend: { display: false },
      tooltip: {
        backgroundColor: tok('--shell', '#08281F'), padding: 12, cornerRadius: 8, boxPadding: 6, usePointStyle: true,
        callbacks: { label: function (c) { return ' ' + c.dataset.label + ': ' + full(c.parsed.y); } }
      }
    },
    scales: {
      x: { grid: { display: false }, border: { display: false }, ticks: { color: text, maxRotation: 0, autoSkip: true, maxTicksLimit: 6 } },
      y: { beginAtZero: true, border: { display: false }, grid: { color: grid }, ticks: { color: text, maxTicksLimit: 5, callback: function (v) { return (v < 0 ? '-' : '') + d.symbol + compact.format(Math.abs(v)); } } }
    }
  };

  var area = function (canvas, color) {
    var g = canvas.getContext('2d').createLinearGradient(0, 0, 0, canvas.parentNode.clientHeight);
    g.addColorStop(0, color + '33');
    g.addColorStop(1, color + '00');
    return g;
  };
  var line = function (label, data, color, fill) {
    return { label: label, data: data, borderColor: color, backgroundColor: fill || color, fill: !!fill, borderWidth: 2, cubicInterpolationMode: 'monotone', pointRadius: 0, pointHoverRadius: 4 };
  };

  new Chart(el, {
    type: 'line',
    data: { labels: d.labels, datasets: [line('Sales', d.sales, primary, area(el, primary)), line('Expenses', d.expenses, warn)] },
    options: options
  });

  var pel = document.getElementById('dash-profit');
  if (!pel || !d.profit) return;
  new Chart(pel, {
    type: 'line',
    data: { labels: d.labels, datasets: [line('Gross profit', d.profit, second, area(pel, second))] },
    options: options
  });
})();

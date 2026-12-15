/**
 * Tailwind build config — the whole app palette lives HERE.
 * Every existing utility class (bg-blue-600, text-emerald-700, border-slate-200 ...) resolves
 * to the blue palette below, so JS-generated markup stays consistent without edits.
 *
 * To change the look, edit the scales below and run:  npm run build:css
 * Status colours: only `red` (danger / out of stock / defective) and `amber` (low stock) are NOT blue.
 * Want a strictly all-blue UI? Point `red` and `amber` at `blue` scales at the bottom of this file.
 */
const blue = {
  50:'#f3f8ff',100:'#e3efff',200:'#c8dfff',300:'#9cc4fb',400:'#619df3',
  500:'#3b7de8',600:'#2563d6',700:'#1d4fb4',800:'#1c428f',900:'#1b3a73',950:'#11264d'
};
const slate = {            // blue-tinted neutrals
  50:'#f6f8fc',100:'#eef2f8',200:'#dfe6f0',300:'#c3cedd',400:'#8c9bb2',
  500:'#64748f',600:'#4a5a75',700:'#36445c',800:'#222e44',900:'#101a2e',950:'#0a1222'
};
const sky = {              // lighter / cyan-leaning blue (used for "success" and secondary accents)
  50:'#f0f9ff',100:'#e0f2fe',200:'#bae6fd',300:'#7dd3fc',400:'#38bdf8',
  500:'#0ea5e9',600:'#0284c7',700:'#0369a1',800:'#075985',900:'#0c4a6e',950:'#082f49'
};
module.exports = {
  content: ['../index.php','../login.php','../partials/**/*.php','../assets/js/**/*.js'],
  theme: {
    extend: {
      fontFamily: { sans: ['ui-sans-serif','system-ui','-apple-system','Segoe UI','Roboto','Helvetica Neue','Arial','sans-serif'] },
      colors: {
        blue, slate, sky,
        brand: blue,
        // everything that used to be a different hue -> blue family
        indigo: blue, violet: blue, purple: blue, fuchsia: blue,
        cyan: sky, teal: sky, emerald: sky, green: sky, lime: sky,
        zinc: slate, gray: slate, neutral: slate, stone: slate,
        // semantic exceptions (keep Tailwind defaults for red & amber/yellow/orange)
      },
      borderRadius: { xl: '0.75rem', '2xl': '0.875rem' },
      boxShadow: { xs: '0 1px 1px rgba(16,26,46,.04)' }
    }
  },
  plugins: []
};

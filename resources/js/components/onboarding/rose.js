// The rose's geometry, shared by the large rose and the falling ones. Petals point up from the flower's centre.
const petal = (w, h) => `M0 6C${-w * 0.7} ${-h * 0.08} ${-w * 1.12} ${-h * 0.72} ${-w * 0.5} ${-h * 0.96}C${-w * 0.2} ${-h * 1.07} ${w * 0.1} ${-h * 0.97} ${w * 0.42} ${-h}C${w * 1.14} ${-h * 0.8} ${w * 0.76} ${-h * 0.1} 0 6Z`;
// The lip that curls outwards and catches the light.
const lip = (w, h) => `M${-w * 0.78} ${-h * 0.68}C${-w * 0.78} ${-h * 0.84} ${-w * 0.66} ${-h * 0.92} ${-w * 0.5} ${-h * 0.96}C${-w * 0.2} ${-h * 1.07} ${w * 0.1} ${-h * 0.97} ${w * 0.42} ${-h}C${w * 0.66} ${-h * 0.92} ${w * 0.78} ${-h * 0.82} ${w * 0.79} ${-h * 0.68}C${w * 0.6} ${-h * 0.84} ${w * 0.3} ${-h * 0.9} ${w * 0.05} ${-h * 0.87}C${-w * 0.25} ${-h * 0.94} ${-w * 0.6} ${-h * 0.86} ${-w * 0.78} ${-h * 0.68}Z`;

const ring = (count, width, height, turn, deep, mid, rim) => ({
  count, height, deep, mid, rim, path: petal(width, height), lip: lip(width, height),
  // Slightly uneven angles and sizes keep the petals from looking stamped.
  petals: Array.from({ length: count }, (_, n) => ({ turn: turn + (n * 360) / count + [0, 5, -4, 3, -6, 4][n % 6], size: [1, 0.95, 1.03, 0.97, 1.01, 0.94][n % 6] })),
});

// Outermost first, so inner petals are painted on top.
export const rings = [
  ring(6, 62, 110, 8, '#4d0319', '#a30f38', '#dd3f66'),
  ring(6, 55, 94, 38, '#470217', '#980c33', '#d2355d'),
  ring(5, 50, 77, 14, '#400114', '#8b092d', '#c62b54'),
  ring(5, 41, 60, 50, '#390112', '#7e0728', '#ba234b'),
  ring(4, 32, 45, 20, '#320010', '#710523', '#ad1c43'),
  ring(3, 24, 31, 55, '#2b000d', '#64041e', '#a0173b'),
];

export const heart = 'M-9 3C-12 -8 2 -14 9 -6C15 2 6 12 -2 9C-9 6 -6 -4 1 -4C6 -3 5 3 1 3';

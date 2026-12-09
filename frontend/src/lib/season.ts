// SOW 2.1: the text colour that reads best on a season's colour (dark on light colours, white on dark ones), by the
// WCAG relative luminance. Used by the seasonal banner and the highlights that take the season's colour.
export function seasonInk(colour: string): "#07090A" | "#FFFFFF" {
  const hex = /^#[0-9a-f]{6}$/i.test(colour) ? colour.slice(1) : "2FD36B";
  const [r, g, b] = [0, 2, 4]
    .map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
    .map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
  return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.35 ? "#07090A" : "#FFFFFF";
}

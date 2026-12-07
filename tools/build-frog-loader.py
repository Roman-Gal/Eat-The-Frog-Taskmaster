"""Build the standalone animated SVG from the generated PNG, without raster edits."""
from pathlib import Path
import base64

root = Path(__file__).resolve().parents[1]
data = base64.b64encode((root/'public/assets/fat-frog.png').read_bytes()).decode()
svg = '''<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 1303 1186" role="img" aria-label="Жовта жаба дихає: міхур під підборіддям роздувається й здувається">
<style>@media(prefers-reduced-motion:reduce){.breath{display:none}}</style>
<defs><image id="frog" width="1303" height="1186" xlink:href="data:image/png;base64,DATA"/><clipPath id="sac"><path d="M458 355 Q650 405 843 355 C885 382 917 421 919 472 C925 565 816 636 684 651 C548 664 441 624 394 551 C356 494 371 416 414 382Z"/></clipPath></defs>
<use xlink:href="#frog"/>
<g class="breath" transform="translate(650 365)"><g><animateTransform attributeName="transform" type="scale" values="1 1;1.075 1.22;1 1" keyTimes="0;0.5;1" calcMode="spline" keySplines=".4 0 .4 1;.4 0 .4 1" dur="2.6s" repeatCount="indefinite"/><g transform="translate(-650 -365)" clip-path="url(#sac)"><use xlink:href="#frog"/></g></g></g></svg>'''.replace('DATA', data)
(root/'public/assets/fat-frog-breathing.svg').write_text(svg, encoding='utf-8')

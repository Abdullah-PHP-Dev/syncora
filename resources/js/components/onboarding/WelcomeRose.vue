<template>
  <!-- A rose that opens from its centre, drawn as layered petals (no image or animation library). Decorative only. -->
  <div class="wm-rose" aria-hidden="true">
    <svg class="wm-rose-art" viewBox="-130 -125 260 370">
      <defs>
        <linearGradient v-for="(ring, i) in rings" :id="'wmPetal' + i" :key="'g' + i" x1=".3" y1="1" x2=".6" y2="0">
          <stop offset="0" :stop-color="ring.deep" /><stop offset=".6" :stop-color="ring.mid" /><stop offset="1" :stop-color="ring.rim" />
        </linearGradient>
        <radialGradient id="wmShade"><stop offset=".5" stop-color="#22000a" stop-opacity=".7" /><stop offset="1" stop-color="#22000a" stop-opacity="0" /></radialGradient>
        <linearGradient id="wmLeaf" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#4f8f69" /><stop offset="1" stop-color="#143d2a" /></linearGradient>
      </defs>

      <path class="wm-stem" pathLength="1" d="M0 40C6 100 -10 160 6 238" />
      <g transform="translate(-1 138) rotate(-62)"><g class="wm-leaf"><path d="M0 0C-24 -22 -22 -62 0 -92C22 -62 24 -22 0 0Z" fill="url(#wmLeaf)" /><path class="wm-vein" d="M0 -2V-80M0 -24l-11 -12M0 -24l11 -12M0 -46l-10 -11M0 -46l10 -11" /></g></g>
      <g transform="translate(-1 176) rotate(58)"><g class="wm-leaf is-late"><path d="M0 0C-21 -19 -19 -54 0 -80C19 -54 21 -19 0 0Z" fill="url(#wmLeaf)" /><path class="wm-vein" d="M0 -2V-70M0 -20l-10 -11M0 -20l10 -11M0 -40l-9 -10M0 -40l9 -10" /></g></g>

      <g v-for="(ring, i) in rings" :key="i">
        <circle v-if="i" class="wm-shade" :r="ring.height * 1.16" fill="url(#wmShade)" />
        <g v-for="(p, n) in ring.petals" :key="n" :transform="'rotate(' + p.turn + ') scale(' + p.size + ')'">
          <g class="wm-petal" :style="{ animationDelay: (0.5 + (rings.length - 1 - i) * 0.16 + n * 0.04) + 's' }">
            <path class="wm-petal-shadow" :d="ring.path" transform="translate(3 4)" />
            <path :d="ring.path" :fill="'url(#wmPetal' + i + ')'" />
            <path class="wm-lip" :d="ring.lip" />
          </g>
        </g>
      </g>
      <path class="wm-heart" :d="heart" />
    </svg>
  </div>
</template>

<script>
import { heart, rings } from './rose';

export default { name: 'WelcomeRose', data: () => ({ rings, heart }) };
</script>

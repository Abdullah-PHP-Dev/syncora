<template>
  <!-- Roses and petals falling the full height of the screen. Decorative: never takes clicks or focus. -->
  <div class="wm-fall" :class="'is-' + layer" aria-hidden="true">
    <svg v-if="layer === 'back'" class="wm-fall-defs" viewBox="-120 -120 240 240">
      <symbol id="wmBloom" viewBox="-120 -120 240 240">
        <!-- Three flat, bright rings: the full rose's shading turns into a dark dot at this size. -->
        <g v-for="(ring, i) in tiny" :key="i" :fill="ring.fill">
          <path v-for="(p, n) in ring.petals" :key="n" :d="ring.path" :transform="'rotate(' + p.turn + ')'" />
        </g>
      </symbol>
      <linearGradient id="wmLoose" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="#d92a58" /><stop offset="1" stop-color="#ff8fab" /></linearGradient>
    </svg>
    <span v-for="(f, i) in flowers" :key="i" class="wm-fall-item" :style="f.style">
      <span class="wm-fall-sway" :style="f.sway">
        <svg v-if="f.rose" class="wm-fall-rose" viewBox="0 0 240 240"><use href="#wmBloom" width="240" height="240" /></svg>
        <svg v-else class="wm-fall-petal" viewBox="0 0 40 46"><path d="M20 46C5 36 -4 16 7 4C12 -1 17 4 21 4C25 4 30 -2 35 5C44 18 35 37 20 46Z" fill="url(#wmLoose)" /><path d="M20 43C16 30 15 18 21 7" fill="none" stroke="#ffd0da" stroke-opacity=".3" /></svg>
      </span>
    </span>
  </div>
</template>

<script>
import { rings } from './rose';

const between = (a, b) => a + Math.random() * (b - a);

const CARD = 1000; // .wm max-width

export default {
  name: 'FallingRoses',
  props: {
    // back: behind the card, endless. panel: inside the rose panel, endless and quieter.
    // front: one light shower over the card on opening, then the text stays clear.
    layer: { type: String, default: 'back' },
  },
  data: () => ({
    tiny: [[0, '#ff6f93'], [2, '#e8315f'], [4, '#a80f3a']].map(([i, fill]) => ({ ...rings[i], fill })),
  }),
  created() {
    const wide = window.innerWidth;
    const small = wide < 700;
    const { layer } = this;
    const count = { back: small ? 44 : 120, panel: small ? 14 : 26, front: small ? 10 : 22 }[layer];
    // The card hides the middle of a wide screen, so most flowers fall in the open space beside it.
    const side = layer === 'back' && wide > CARD + 120 ? (1 - CARD / wide) / 2 : 0;
    this.flowers = Array.from({ length: count }, (_, i) => {
      const lane = (i * 0.618034 + between(0, 0.04)) % 1; // golden-ratio steps: even, never in a row
      const open = side && i % 5 !== 0;
      const x = open ? (lane < 0.5 ? lane * 2 * side : 1 - (1 - lane) * 2 * side) : lane;
      const rose = i % (layer === 'front' ? 4 : 2) === 0;
      const depth = Math.random(); // 0 far away, 1 close
      // Tiny, like drifting particles.
      const size = rose ? { back: 9 + depth * 11, panel: 7 + depth * 7, front: 10 + depth * 6 }[layer] : 4 + depth * 5;
      return {
        rose,
        style: {
          left: `${x * 100}%`,
          width: `${size}px`,
          marginLeft: `${-size / 2}px`,
          opacity: { back: 0.92 + depth * 0.08, panel: 0.35 + depth * 0.35, front: 0.95 }[layer],
          animationDuration: `${layer === 'front' ? between(3.6, 5.2) : 14 - depth * 5 + between(-1, 1)}s`,
          animationDelay: `${layer === 'front' ? between(0, 1.4) : (i / count) * 7}s`,
        },
        sway: { animationDuration: `${between(3, 5)}s`, animationDelay: `${-between(0, 4)}s` },
      };
    });
  },
};
</script>

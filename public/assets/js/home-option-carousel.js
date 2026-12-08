const carousel = document.querySelector('[data-home-carousel]');

if (carousel) {
    const slides = [...carousel.querySelectorAll('[data-carousel-slide]')];
    const pickers = [...carousel.querySelectorAll('[data-carousel-picker]')];
    const controls = carousel.querySelector('[data-carousel-controls]');
    const toggle = carousel.querySelector('[data-carousel-toggle]');
    const toggleIcon = carousel.querySelector('[data-carousel-toggle-icon]');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let current = 0;
    let playing = !reducedMotion.matches;
    let hovering = false;
    let timer;

    function show(index) {
        current = index;
        slides.forEach((slide, position) => {
            const active = position === current;
            slide.inert = !active;
            slide.hidden = !active;
            pickers[position].setAttribute('aria-pressed', String(active));
        });
    }

    function schedule() {
        window.clearTimeout(timer);
        if (playing && !hovering && !carousel.contains(document.activeElement) && !document.hidden) {
            timer = window.setTimeout(() => {
                show((current + 1) % slides.length);
                schedule();
            }, 6500);
        }
    }

    function setPlaying(value) {
        playing = value;
        toggle.setAttribute('aria-label', playing ? toggle.dataset.pauseLabel : toggle.dataset.playLabel);
        toggleIcon.textContent = playing ? 'Ⅱ' : '▶';
        schedule();
    }

    pickers.forEach((picker, index) => {
        picker.addEventListener('click', () => {
            show(index);
            schedule();
        });
    });
    carousel.querySelectorAll('[data-carousel-step]').forEach((arrow) => {
        arrow.addEventListener('click', () => {
            const step = Number(arrow.dataset.carouselStep);
            show((current + step + slides.length) % slides.length);
            schedule();
        });
    });
    toggle.addEventListener('click', () => setPlaying(!playing));
    carousel.addEventListener('pointerenter', (event) => {
        if (event.pointerType !== 'touch') {
            hovering = true;
            schedule();
        }
    });
    carousel.addEventListener('pointerleave', () => {
        hovering = false;
        schedule();
    });
    carousel.addEventListener('focusin', schedule);
    carousel.addEventListener('focusout', () => window.requestAnimationFrame(schedule));
    document.addEventListener('visibilitychange', schedule);
    reducedMotion.addEventListener('change', (event) => setPlaying(!event.matches));
    controls.hidden = false;
    carousel.querySelector('[data-carousel-arrows]').hidden = false;
    setPlaying(playing);
}

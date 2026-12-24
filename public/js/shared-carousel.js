/**
 * Swipeable media carousel: images first, then the product video.
 * Touch and trackpads swipe; a mouse drags or uses the arrows and dots.
 * The video plays only while its slide is visible.
 */
function initCarousel(root) {
    const slides = root.querySelector('.slides');
    const dots = root.querySelector('.dots');
    const count = slides.children.length;
    const current = () => (slides.clientWidth ? Math.round(slides.scrollLeft / slides.clientWidth) : 0);
    const go = (index) => slides.scrollTo({
        left: Math.max(0, Math.min(count - 1, index)) * slides.clientWidth,
        behavior: 'smooth',
    });

    const arrow = (name, label, step) => {
        let button = root.querySelector('.nav.' + name);
        if (! button) {
            button = document.createElement('button');
            button.type = 'button';
            button.className = 'nav ' + name;
            button.setAttribute('aria-label', label);
            button.textContent = step < 0 ? '\u2039' : '\u203A';
            root.appendChild(button);
        }
        button.hidden = count < 2;
        button.onclick = () => go(current() + step);

        return button;
    };
    const previous = arrow('prev', 'Sebelumnya', -1);
    const next = arrow('next', 'Berikutnya', 1);

    dots.innerHTML = '';
    dots.hidden = count < 2;
    for (let index = 0; index < count; index++) {
        const dot = document.createElement('button');
        dot.type = 'button';
        dot.className = 'dot';
        dot.setAttribute('aria-label', 'Media ' + (index + 1));
        dot.onclick = () => go(index);
        dots.appendChild(dot);
    }

    const update = () => {
        const visible = current();
        previous.disabled = visible === 0;
        next.disabled = visible >= count - 1;
        [...dots.children].forEach((dot, index) => dot.classList.toggle('active', index === visible));
        [...slides.children].forEach((slide, index) => {
            const video = slide.querySelector('video');
            if (! video) {
                return;
            }
            if (index === visible) {
                video.play().catch(() => {});
            } else {
                video.pause();
            }
        });
    };

    // A mouse cannot swipe: dragging moves the slides, and letting go settles
    // on the nearest one. Touch keeps the browser's own swipe.
    let drag = null;
    slides.onpointerdown = (event) => {
        if (event.pointerType !== 'mouse' || event.button !== 0 || count < 2 || event.target.closest('video')) {
            return;
        }
        drag = { x: event.clientX, left: slides.scrollLeft, moved: false };
        slides.style.scrollSnapType = 'none';
    };
    slides.onpointermove = (event) => {
        if (! drag) {
            return;
        }
        const distance = event.clientX - drag.x;
        drag.moved ||= Math.abs(distance) > 4;
        slides.scrollLeft = drag.left - distance;
    };
    const endDrag = () => {
        if (! drag) {
            return;
        }
        const travelled = slides.scrollLeft - drag.left;
        const start = Math.round(drag.left / slides.clientWidth);
        drag = null;
        slides.style.scrollSnapType = '';
        go(Math.abs(travelled) > slides.clientWidth / 5 ? start + Math.sign(travelled) : start);
    };
    slides.onpointerup = endDrag;
    slides.onpointerleave = endDrag;
    slides.ondragstart = (event) => event.preventDefault();

    slides.onscroll = update;
    slides.scrollLeft = 0;
    update();
}

/**
 * Builds the slides for a product: one per image URL, then the video if it has one.
 */
function renderSlides(slides, imageUrls, videoUrl) {
    slides.innerHTML = '';
    for (const url of imageUrls) {
        const slide = document.createElement('div');
        slide.className = 'slide';
        const image = document.createElement('img');
        image.src = url;
        image.alt = '';
        slide.appendChild(image);
        slides.appendChild(slide);
    }
    if (! videoUrl) {
        return;
    }
    const slide = document.createElement('div');
    slide.className = 'slide';
    const video = document.createElement('video');
    video.src = videoUrl;
    video.controls = true;
    video.muted = true;
    video.loop = true;
    video.preload = 'metadata';
    video.playsInline = true;
    slide.appendChild(video);
    slides.appendChild(slide);
}

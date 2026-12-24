@extends('layouts.shared')

@section('title', 'Mega Stationery Katalog')

@section('content')
    <div class="page">
        <header class="topbar">
            <div class="brand">
                <img class="logo" src="{{ asset('images/ms_logo.png') }}" alt="MS">
                Mega Stationery Katalog
            </div>
            <div class="scope">
                {{ $selectedCategoryName }}
                @if ($share->search)
                    · Pencarian: “{{ $share->search }}”
                @endif
                · Berlaku sampai {{ $share->expires_at->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB
            </div>
            @if (! $share->category_id)
                <nav class="chips">
                    <button class="chip active" data-category="">Semua</button>
                    @foreach ($categories as $category)
                        <button class="chip" data-category="{{ $category->id }}">{{ $category->name }}</button>
                    @endforeach
                </nav>
            @endif
        </header>
        <main id="grid" class="grid">
            <div class="empty muted">Memuat katalog…</div>
        </main>
    </div>
    <dialog id="modal" class="modal">
        <button id="modal-close" class="back" type="button" aria-label="Kembali">‹</button>
        <div class="carousel">
            <div class="slides"></div>
            <div class="dots"></div>
        </div>
        <section class="detail">
            <div class="row">
                <span class="code"></span>
                <span class="muted size"></span>
            </div>
            <h1 class="name"></h1>
            <div class="price">
                <span>Harga</span>
                <strong></strong>
            </div>
            <div class="desc">
                <h2>Deskripsi</h2>
                <p></p>
            </div>
        </section>
    </dialog>
@endsection

@push('scripts')
    <script src="{{ asset('js/shared-carousel.js?v=1.0.3') }}"></script>
    <script>
        let page = 1, loading = false, finished = false, category = '';
        const grid = document.getElementById('grid');
        const esc = (value) => String(value ?? '').replace(/[&<>'"]/g, (character) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            "'": '&#39;',
            '"': '&quot;',
        }[character]));

        async function load() {
            if (loading || finished) {
                return;
            }

            loading = true;

            try {
                const response = await fetch(@json(route('shared-catalog.videos', $token)) + '?page=' + page + '&category_id=' + category);

                if (! response.ok) {
                    throw 0;
                }

                const payload = await response.json();

                if (page === 1) {
                    grid.innerHTML = '';
                }


                for (const video of payload.data) {
                    const card = document.createElement('a');
                    card.className = 'card';
                    card.href = video.detail_url;
                    card.innerHTML = (video.cover_url
                        ? `<img src="${esc(video.cover_url)}" alt="">`
                        : video.video_url
                            ? `<video src="${esc(video.video_url)}" muted playsinline preload="metadata"></video>`
                            : '')
                        + `
                            <span class="fade"></span>
                            <span class="info">
                                <span class="code">${esc(video.code)}</span>
                                <span class="name">${esc(video.name)}</span>
                                <span class="price">${esc(video.price)}</span>
                                ${video.description ? `<span class="desc">${esc(video.description)}</span>` : ''}
                            </span>`;
                    card.addEventListener('click', (event) => {
                        if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) {
                            return;
                        }

                        event.preventDefault();
                        openModal(video);
                    });
                    grid.appendChild(card);
                }

                finished = payload.meta.current_page >= payload.meta.last_page;

                if (! payload.data.length && page === 1) {
                    grid.innerHTML = '<div class="empty muted">Tidak ada produk dalam katalog ini.</div>';
                }

                page++;
            } catch (error) {
                if (page === 1) {
                    grid.innerHTML = '<div class="empty muted">Katalog tidak dapat dimuat.</div>';
                }
            } finally {
                loading = false;
            }
        }

        document.querySelectorAll('[data-category]').forEach((button) => {
            button.onclick = () => {
                document.querySelectorAll('[data-category]').forEach((chip) => chip.classList.remove('active'));
                button.classList.add('active');
                category = button.dataset.category;
                page = 1;
                finished = false;
                grid.innerHTML = '<div class="empty muted">Memuat katalog…</div>';
                load();
            };
        });

        const modal = document.getElementById('modal');
        const modalCarousel = modal.querySelector('.carousel');
        const modalSlides = modal.querySelector('.slides');

        function openModal(video, pushHistory = true) {
            modal.querySelector('.code').textContent = video.code;
            modal.querySelector('.size').textContent = video.size ?? '';
            modal.querySelector('.name').textContent = video.name;
            modal.querySelector('.price strong').textContent = video.price;
            modal.querySelector('.desc p').textContent = video.description || 'Tidak ada deskripsi.';
            renderSlides(modalSlides, video.image_urls, video.video_url);
            modal.scrollTop = 0;
            if (! modal.open) {
                modal.showModal();
            }
            initCarousel(modalCarousel);

            if (pushHistory) {
                history.pushState({ modalVideo: video }, '', video.detail_url);
            }
        }

        function closeModal() {
            modal.close();
            modalSlides.querySelectorAll('video').forEach((player) => {
                player.removeAttribute('src');
                player.load();
            });
            modalSlides.innerHTML = '';
        }

        document.getElementById('modal-close').onclick = () => history.back();

        modal.addEventListener('cancel', (event) => {
            event.preventDefault();
            history.back();
        });

        addEventListener('popstate', (event) => {
            if (event.state?.modalVideo) {
                openModal(event.state.modalVideo, false);
            } else if (modal.open) {
                closeModal();
            }
        });

        addEventListener('scroll', () => {
            if (innerHeight + scrollY > document.body.offsetHeight - 500) {
                load();
            }
        });

        load();
    </script>
@endpush

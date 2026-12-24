@extends('layouts.shared')

@section('title')
    {{ $video->product_name }} · Mega Stationery Katalog
@endsection

@section('content')
    <div class="page">
        <a class="back" href="{{ route('shared-catalog.show', $token) }}" aria-label="Kembali">‹</a>
        <div id="carousel" class="carousel">
            <div class="slides">
                @foreach ($imageUrls as $imageUrl)
                    <div class="slide"><img src="{{ $imageUrl }}" alt=""></div>
                @endforeach
                @if ($video->video_path)
                    <div class="slide">
                        <video src="{{ route('shared-catalog.media', [$token, $video]) }}" controls muted playsinline loop preload="metadata"></video>
                    </div>
                @endif
            </div>
            <div class="dots"></div>
        </div>
        <section class="detail">
            <div class="row">
                <span class="code">{{ $video->product_code }}</span>
                @if ($video->video_path)
                    <span class="muted">{{ number_format($video->video_size_bytes / 1048576, 1) }} MB</span>
                @endif
            </div>
            <h1 class="name">{{ $video->product_name }}</h1>
            <div class="price">
                <span>Harga</span>
                <strong>{{ $price }}</strong>
            </div>
            <div class="desc">
                <h2>Deskripsi</h2>
                <p>{{ $description }}</p>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/shared-carousel.js?v=1.0.3') }}"></script>
    <script>
        initCarousel(document.getElementById('carousel'));
    </script>
@endpush

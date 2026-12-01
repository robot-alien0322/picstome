{{--
    Eugene fork print store: the photo shown as the product would look (pure CSS, no mockup images).
    $cat: print | fine_art | canvas | metal. $style: aspect ratio + cropped background of the photo.
    The background-position is bound to the crop in the page's Alpine scope (pos()) when available.
--}}
@php
    $box = $small ? 'max-h-full max-w-[70%] w-[70%]' : 'max-h-full max-w-[75%] w-[75%]';
@endphp
<div class="flex h-full w-full items-center justify-center">
    @switch($cat)
        @case('framed')
        @case('framed_mat')
            {{-- Classic frame (frame color from the chosen option), optional white mat --}}
            @php($frame = \App\Models\PrintProduct::SWATCHES[$color ?? 'black'] ?? '#1c1c1c')
            <div class="{{ $box }}" style="background: {{ $frame }}; padding: {{ $small ? '6%' : '5%' }}; box-shadow: 0 14px 28px rgba(0,0,0,.35), inset 0 0 0 1px rgba(255,255,255,.08)">
                <div style="background: #fbfbf9; padding: {{ $cat === 'framed_mat' ? '12%' : '0' }}; box-shadow: inset 0 2px 6px rgba(0,0,0,.25)">
                    <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
                </div>
            </div>
            @break
        @case('canvas')
            {{-- Wrapped canvas: photo face + a darker mirrored side edge, slight turn --}}
            <div class="{{ $box }}" style="perspective: 900px">
                <div class="relative" style="transform: rotateY(-14deg); transform-style: preserve-3d; box-shadow: 18px 22px 30px rgba(0,0,0,.35)">
                    <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
                    <div class="absolute inset-y-0 -right-[7%] w-[7%] origin-left" style="{{ $style }};transform: rotateY(90deg);filter: brightness(.55);transform-origin: left"></div>
                </div>
            </div>
            @break
        @case('metal')
            {{-- Metal: edge-to-edge, glossy sheen, floating shadow --}}
            <div class="{{ $box }} relative" style="box-shadow: 0 24px 40px rgba(0,0,0,.4); border-radius: 3px; overflow: hidden">
                <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
                <div class="pointer-events-none absolute inset-0" style="background: linear-gradient(125deg, rgba(255,255,255,.28) 0%, rgba(255,255,255,0) 38%, rgba(255,255,255,0) 70%, rgba(255,255,255,.12) 100%)"></div>
            </div>
            @break
        @case('fine_art')
            {{-- Fine art: wide soft-white margin like a matted print --}}
            <div class="{{ $box }}" style="background: #f7f5f0; padding: 9%; box-shadow: 0 10px 24px rgba(0,0,0,.25)">
                <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
            </div>
            @break
        @default
            {{-- Photo print: thin white border, paper shadow --}}
            <div class="{{ $box }}" style="background: #fff; padding: 3%; box-shadow: 0 8px 20px rgba(0,0,0,.28)">
                <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
            </div>
    @endswitch
</div>

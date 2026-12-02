{{--
    Eugene fork print store: the photo shown as the product would look (pure CSS, no mockup images).
    $cat: print | fine_art | canvas | metal. $style: aspect ratio + cropped background of the photo.
    The background-position is bound to the crop in the page's Alpine scope (pos()) when available.
--}}
@php
    // Fit the whole mockup (photo + border/mat/frame) inside the preview, portrait or landscape:
    // work out the mockup's overall aspect ratio, then take the largest width that fits both ways.
    // Borders are fractions of the mockup's own width (p = frame/paper, q = mat), so they scale with it.
    $r = preg_match('/aspect-ratio:([\d.]+)/', $style, $m) ? max((float) $m[1], 0.05) : 1.5;
    [$p, $q] = match ($cat) {
        'framed' => [$small ? 0.06 : 0.05, 0.0],
        'framed_mat' => [$small ? 0.06 : 0.05, 0.12],
        // Photo and fine art prints ship borderless (fillPrintArea), so no paper margin in the preview.
        default => [0.0, 0.0],
    };
    $outerRatio = 1 / ((1 - 2 * $p) * (1 - 2 * $q) / $r + 2 * $q * (1 - 2 * $p) + 2 * $p);
    $maxW = $cat === 'canvas' ? ($small ? 64 : 68) : ($small ? 72 : 78);
    $maxH = $small ? 78 : 86;
    $box = '';
    $size = '--w:min('.$maxW.'cqw, calc('.$maxH.'cqh * '.round($outerRatio, 4).'));width:var(--w);flex:none;';
    $pad = fn (float $f) => 'padding:calc(var(--w) * '.round($f, 4).')';
@endphp
<div class="flex h-full w-full items-center justify-center" style="container-type: size">
    @switch($cat)
        @case('framed')
        @case('framed_mat')
            {{-- Classic frame (frame color from the chosen option), optional white mat --}}
            @php($frame = \App\Models\PrintProduct::SWATCHES[$color ?? 'black'] ?? '#1c1c1c')
            <div style="{{ $size }}background: {{ $frame }}; {{ $pad($p) }}; box-shadow: 0 14px 28px rgba(0,0,0,.35), inset 0 0 0 1px rgba(255,255,255,.08)">
                <div style="background: #fbfbf9; {{ $pad((1 - 2 * $p) * $q) }}; box-shadow: inset 0 2px 6px rgba(0,0,0,.25)">
                    <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
                </div>
            </div>
            @break
        @case('canvas')
            {{-- Wrapped canvas: photo face + a darker mirrored side edge, slight turn --}}
            <div style="{{ $size }}perspective: 900px">
                <div class="relative" style="transform: rotateY(-14deg); transform-style: preserve-3d; box-shadow: 18px 22px 30px rgba(0,0,0,.35)">
                    <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
                    <div class="absolute inset-y-0 -right-[7%] w-[7%] origin-left" style="{{ $style }};transform: rotateY(90deg);filter: brightness(.55);transform-origin: left"></div>
                </div>
            </div>
            @break
        @case('metal')
            {{-- Metal: edge-to-edge, glossy sheen, floating shadow --}}
            <div class="relative" style="{{ $size }}box-shadow: 0 24px 40px rgba(0,0,0,.4); border-radius: 3px; overflow: hidden">
                <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
                <div class="pointer-events-none absolute inset-0" style="background: linear-gradient(125deg, rgba(255,255,255,.28) 0%, rgba(255,255,255,0) 38%, rgba(255,255,255,0) 70%, rgba(255,255,255,.12) 100%)"></div>
            </div>
            @break
        @case('fine_art')
            {{-- Fine art: borderless on cotton paper, soft shadow --}}
            <div style="{{ $size }}background: #f7f5f0; {{ $pad($p) }}; box-shadow: 0 10px 24px rgba(0,0,0,.25)">
                <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
            </div>
            @break
        @default
            {{-- Photo print: borderless, paper shadow --}}
            <div style="{{ $size }}background: #fff; {{ $pad($p) }}; box-shadow: 0 8px 20px rgba(0,0,0,.28)">
                <div style="{{ $style }}" x-bind:style="`{{ $style }};background-position:${typeof pos === 'function' ? pos() : '50% 50%'}`"></div>
            </div>
    @endswitch
</div>

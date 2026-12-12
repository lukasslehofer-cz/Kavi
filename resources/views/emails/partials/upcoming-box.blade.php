{{--
    Pražírny měsíce dalšího boxu (data z UpcomingBoxMailable::boxViewData()).

    Blok je pro všechny zákazníky stejný: žádné konkrétní kávy ani počty balení, ty
    popisuje až tabulka předplatného v upcoming-box-actions. Popis pražírny tu záměrně
    není, odsouval předplatné a platbu hluboko dolů - zájemce si ho přečte na webu.

    $roasteries   name, place, url, image_url; prázdné = měsíc ještě není zadaný
    $pendingText  náhradní věta, když pražírny chybí (volitelná)
--}}
@if($roasteries)
<div style="font-size: 11px; color: #76716C; margin: 0 0 8px 0; text-transform: uppercase; letter-spacing: 0.15em;">
    {{ __('emails.upcoming_box.contents_label', [], $locale) }}
</div>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="border-top: 2px solid #CA4136; margin: 0 0 20px 0;">
    @foreach($roasteries as $roastery)
    <tr>
        @if($roastery['image_url'])
        <td width="120" style="width: 120px; padding: 16px 20px 16px 0; border-bottom: 1px solid #bcbeb1; vertical-align: middle;">
            @if($roastery['url'])<a href="{{ $roastery['url'] }}" style="text-decoration: none;">@endif<img src="{{ $roastery['image_url'] }}" alt="{{ $roastery['name'] }}" width="120" style="width: 120px; max-width: 120px; height: auto; display: block; border: 0; font-size: 12px; color: #76716C;">@if($roastery['url'])</a>@endif
        </td>
        @endif
        <td @if(! $roastery['image_url']) colspan="2" @endif style="padding: 16px 0; border-bottom: 1px solid #bcbeb1; vertical-align: middle;">
            <div style="font-size: 20px; color: #1c1c1c; margin-bottom: 4px; letter-spacing: -0.01em; line-height: 1.2;">
                @if($roastery['url'])
                <a href="{{ $roastery['url'] }}" style="color: #1c1c1c; text-decoration: none;">{{ $roastery['name'] }}</a>
                @else
                {{ $roastery['name'] }}
                @endif
            </div>
            @if($roastery['place'])
            <div style="font-size: 14px; color: #76716C; line-height: 1.5;">{{ $roastery['place'] }}</div>
            @endif
            {{-- Neaktivní pražírna nemá veřejnou stránku, odkaz by vedl na 404 --}}
            @if($roastery['url'])
            <div style="font-size: 14px; line-height: 1.5; margin-top: 8px;">
                <a href="{{ $roastery['url'] }}" style="color: #CA4136; text-decoration: none;">{{ __('monthly.roasteries.more_about', [], $locale) }} &rarr;</a>
            </div>
            @endif
        </td>
    </tr>
    @endforeach
</table>
<p style="font-size: 16px; color: #1c1c1c; line-height: 1.6; margin: 0 0 40px 0;">
    {{ __('emails.upcoming_box.set_note', ['month' => $monthLocative], $locale) }}
</p>
@elseif(! empty($pendingText))
<p style="font-size: 16px; color: #1c1c1c; line-height: 1.6; margin: 0 0 40px 0;">
    {{ $pendingText }}
</p>
@endif

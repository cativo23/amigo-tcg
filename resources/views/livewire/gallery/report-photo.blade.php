{{-- One "Report photo" control per member photo on the card; each opens the same dialog with that photo selected. --}}
<div class="crd-report" x-data="{ open(id) { $wire.itemId = id; $wire.status = ''; this.$refs.dialog.showModal(); } }">
    @push('head')
        @vite('resources/css/ui.css')
    @endpush

    <div class="crd-report__links">
        @foreach ($photos as $photo)
            <button type="button" class="crd-inline crd-report__link" x-on:click="open({{ $photo['id'] }})">
                {{ count($photos) > 1 ? 'Report photo: '.$photo['label'] : 'Report photo' }}
            </button>
        @endforeach
    </div>

    <x-ui.dialog id="report-photo" title="Report this photo" x-ref="dialog" x-on:click.self="$el.close()" wire:ignore.self>
        @if ($status === 'sent')
            <p role="status">Thanks, your report was received. I review reports within 7 days.</p>
            <button type="button" class="btn" x-on:click="$refs.dialog.close()">Close</button>
        @elseif ($status === 'duplicate')
            <p role="status">You already reported this photo. It is waiting for review.</p>
            <button type="button" class="btn" x-on:click="$refs.dialog.close()">Close</button>
        @elseif ($status === 'gone')
            <p role="status">This photo is no longer shown.</p>
            <button type="button" class="btn" x-on:click="$refs.dialog.close()">Close</button>
        @else
            <form wire:submit="send" class="crd-report__form" novalidate>
                @error('form') <x-ui.notice tone="danger">{{ $message }}</x-ui.notice> @enderror
                @error('itemId') <x-ui.notice tone="danger">{{ $message }}</x-ui.notice> @enderror

                <fieldset class="ui-field @error('reason') ui-field--invalid @enderror">
                    <legend class="ui-field__label">What is wrong with it?</legend>
                    @foreach ($reasons as $key => $label)
                        <label class="crd-report__reason">
                            <input type="radio" name="reason" value="{{ $key }}" wire:model="reason">
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                    @error('reason') <p class="ui-field__error" role="alert">{{ $message }}</p> @enderror
                </fieldset>

                <x-ui.field label="Note" for="report-note" hint="Required for “Something else”. Up to 1,000 characters." :error="$errors->first('note')">
                    <textarea id="report-note" rows="3" maxlength="1000" wire:model="note"></textarea>
                </x-ui.field>

                <x-ui.field label="Your email (optional)" for="report-email" hint="Only so I can tell you what I decided. The photo’s owner never sees who reported it." :error="$errors->first('email')">
                    <input id="report-email" type="email" autocomplete="email" wire:model="email">
                </x-ui.field>

                <div class="crd-report__actions">
                    <button type="button" class="crd-inline" x-on:click="$refs.dialog.close()">Cancel</button>
                    <button type="submit" class="btn" wire:loading.attr="disabled">Send report</button>
                </div>
            </form>
        @endif
    </x-ui.dialog>
</div>

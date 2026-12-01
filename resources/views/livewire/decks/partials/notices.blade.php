{{-- Notice templates. The script clones one and fills in {n}; nothing a visitor saved ever goes through innerHTML. --}}
<template data-dk-notice="unavailable">
    <x-ui.notice tone="warning">This browser is not saving decks right now. You can keep building, but nothing is kept once you leave this page.</x-ui.notice>
</template>
<template data-dk-notice="full">
    <x-ui.notice tone="warning">This browser has no room left for decks. Your latest changes are on screen but not saved.</x-ui.notice>
</template>
<template data-dk-notice="unreadable">
    <x-ui.notice tone="warning">The decks saved in this browser could not be read, so you are starting empty. The old data is still stored as a backup.</x-ui.notice>
</template>
<template data-dk-notice="dropped-one">
    <x-ui.notice tone="warning">1 saved card had an invalid value and was skipped.</x-ui.notice>
</template>
<template data-dk-notice="dropped-many">
    <x-ui.notice tone="warning"><span data-dk-n></span> saved cards had invalid values and were skipped.</x-ui.notice>
</template>
<template data-dk-notice="index-failed">
    <x-ui.notice tone="danger">The card list did not load. <button type="button" class="dk-act" data-dk-retry>Try again</button></x-ui.notice>
</template>

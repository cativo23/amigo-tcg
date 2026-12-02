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
<template data-dk-notice="account-offline">
    <x-ui.notice tone="warning">Not saved to your account yet. Your changes are kept in this browser and are sent when the connection is back. <button type="button" class="dk-act" data-dk-account-retry>Try now</button></x-ui.notice>
</template>
<template data-dk-notice="account-signed-out">
    <x-ui.notice tone="warning">Your session has ended. Log in again to send your latest changes to your account; they are kept in this browser until then.</x-ui.notice>
</template>
<template data-dk-notice="account-rejected">
    <x-ui.notice tone="danger">A deck could not be saved to your account: <span data-dk-msg></span> It is kept in this browser.</x-ui.notice>
</template>
<template data-dk-notice="account-load">
    <x-ui.notice tone="warning">Your decks could not be loaded from your account. You are seeing the copy kept in this browser. <button type="button" class="dk-act" data-dk-account-reload>Try again</button></x-ui.notice>
</template>
<template data-dk-notice="account-message">
    <x-ui.notice tone="info"><span data-dk-msg></span></x-ui.notice>
</template>

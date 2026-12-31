// The card editor's "Sold or traded" step: the parts that need no request.

const pad = (n) => String(n).padStart(2, '0');

// The collector's own calendar date. toISOString() would give UTC's, which is
// already tomorrow in the evening west of Greenwich.
export function localDate(offsetDays = 0, now = new Date()) {
    const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + offsetDays);

    return `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;
}

export function saleTotal(price, quantity) {
    const each = Number.parseFloat(price);

    return Number.isFinite(each) && each >= 0
        ? new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(each * quantity)
        : '';
}

export const saleFormData = () => ({
    day: 'today',
    more: false,
    init() {
        this.$wire.saleDate = localDate();
        this.$nextTick(() => this.$el.querySelector('.nw-sale-seg button')?.focus());
    },
    pick(day) {
        this.day = day;
        if (day !== 'other') this.$wire.saleDate = localDate(day === 'today' ? 0 : -1);
    },
    step(by) {
        this.$wire.saleQuantity = Math.min(this.$wire.saleHeld, Math.max(1, Number(this.$wire.saleQuantity) + by));
    },
    get total() { return saleTotal(this.$wire.salePrice, this.$wire.saleQuantity); },
    get maxDate() { return localDate(); },
});

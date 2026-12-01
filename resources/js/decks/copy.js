/** Fills {placeholders} from the values; an unknown placeholder stays as written. Values are never read as patterns. */
export const fill = (template, values) => template.replace(/\{(\w+)\}/g, (whole, key) => (key in values ? String(values[key]) : whole));

// Times the editor's card search against the committed Standard index, the whole list the browser searches.
// Development only, not part of CI: node scripts/decks/time-search.mjs [runs]
import { readFileSync } from 'node:fs';
import { performance } from 'node:perf_hooks';
import { searchCards, nextBatch } from '../../resources/js/decks/search.js';

const cards = JSON.parse(readFileSync(new URL('../../database/data/decks/standard-index.json', import.meta.url), 'utf8'));
const runs = Number(process.argv[2] ?? 200);
const queries = ['a', 'e', 'energy', 'ultra ball', 'zzzz'];

const at = (sorted, p) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * p))];

console.log(`${cards.length} cards, ${runs} runs per query`);
for (const query of queries) {
    for (let i = 0; i < 20; i++) searchCards(cards, query);
    const times = [];
    let found = [];
    for (let i = 0; i < runs; i++) {
        const start = performance.now();
        found = searchCards(cards, query);
        nextBatch(found, 0);
        times.push(performance.now() - start);
    }
    times.sort((a, b) => a - b);
    console.log(`${JSON.stringify(query).padEnd(13)} ${String(found.length).padStart(5)} matches  median ${at(times, 0.5).toFixed(2)} ms  p95 ${at(times, 0.95).toFixed(2)} ms  max ${times[times.length - 1].toFixed(2)} ms`);
}

import test from 'node:test';
import assert from 'node:assert/strict';
import { nearestIndex, parsePoints, setValue, stepFromSlider, stepReading, stopsReadingOnLeave } from './chart-helpers.js';

const fakeSlider = () => {
    const attributes = new Map();
    return {
        getAttribute: (name) => attributes.get(name) ?? null,
        setAttribute: (name, value) => { attributes.set(name, value); },
    };
};

test('the chart reads the nearest day, the first of two equally near ones, and nothing on an empty chart', () => {
    assert.equal(nearestIndex([0, 50, 100], 60), 1);
    assert.equal(nearestIndex([0, 50, 100], 25), 0);
    assert.equal(nearestIndex([], 10), -1);
});

test('arrows step one day and stop at the ends; with no reading yet they step from the newest day', () => {
    assert.equal(stepReading('ArrowLeft', 2, 5), 1);
    assert.equal(stepReading('ArrowRight', 2, 5), 3);
    assert.equal(stepReading('ArrowLeft', 0, 5), 0);
    assert.equal(stepReading('ArrowRight', 4, 5), 4);
    assert.equal(stepReading('ArrowLeft', null, 5), 3);
    assert.equal(stepReading('ArrowRight', null, 5), 4);
});

test('Up steps like Right and Down like Left, as a slider does', () => {
    assert.equal(stepReading('ArrowUp', 2, 5), 3);
    assert.equal(stepReading('ArrowDown', 2, 5), 1);
});

test('Home and End jump to the first and last day, and any other key or an empty chart reads nothing', () => {
    assert.equal(stepReading('Home', 3, 5), 0);
    assert.equal(stepReading('End', 1, 5), 4);
    assert.equal(stepReading('Enter', 1, 5), null);
    assert.equal(stepReading('ArrowLeft', null, 0), null);
});

test('an arrow steps from the value the slider announces, whatever the pointer last read', () => {
    const slider = fakeSlider();
    assert.equal(stepFromSlider(slider, 'ArrowLeft', 5), 3);

    setValue(slider, 1, 'x');
    assert.equal(stepFromSlider(slider, 'ArrowRight', 5), 2);
});

test('a pointer leaving a chart that still has keyboard focus keeps its reading, and losing focus always ends it', () => {
    assert.equal(stopsReadingOnLeave('pointerout', true), false);
    assert.equal(stopsReadingOnLeave('pointerout', false), true);
    assert.equal(stopsReadingOnLeave('focusout', true), true);
});

test('the slider value is the index of the day being read and its value text the reading', () => {
    const slider = fakeSlider();
    setValue(slider, 3, '5 Oct · $1.00');

    assert.equal(slider.getAttribute('aria-valuenow'), '3');
    assert.equal(slider.getAttribute('aria-valuetext'), '5 Oct · $1.00');
});

test('the chart points are read from its attribute, and a missing or broken one is no points', () => {
    assert.deepEqual(parsePoints('[{"x":0}]'), [{ x: 0 }]);
    assert.deepEqual(parsePoints(undefined), []);
    assert.deepEqual(parsePoints('{'), []);
});

import assert from 'node:assert/strict';
import test from 'node:test';
import { editBookingSelection, editSeasonForDate, bookingSlotOptions, calendarAnchorSeasonForDate, calendarSeasonForDate, calendarSeasonsForRange, calendarSlotFilter, mergeSeasonCalendars } from '../../resources/js/Pages/Admin/Bookings/calendarSeasons.js';

const seasons = [
    { id: 8, start_date: '2026-07-01', end_date: '2026-12-31', internal_only: false, inventory: {} },
    { id: 13, start_date: '2027-01-02', end_date: '2027-12-31', internal_only: false, inventory: {} },
    { id: 14, start_date: '2028-01-01', end_date: '2028-12-31', internal_only: true, inventory: {} },
    { id: 16, start_date: '2026-08-12', end_date: '2028-08-12', internal_only: true, inventory: {} },
];

const twoLineInventory = {
    inventory_time_slots: [
        { id: 100, start_time: '13:00:00', is_override_only: true },
        { id: 104, start_time: '13:00:00', is_override_only: false },
        { id: 101, start_time: '13:30:00', is_override_only: true },
    ],
    inventory_slot_ranges: [
        { time_slot_id: 100, start_date: '2026-11-07', end_date: '2026-11-07' },
        { time_slot_id: 100, start_date: '2026-12-12', end_date: '2026-12-12', deleted_at: '2026-10-29' },
        { time_slot_id: 101, start_date: '2026-12-12', end_date: '2026-12-12', internal_only: true },
    ],
};

test('Create Booking offers one time with the correct slot ID for the chosen date', () => {
    assert.deepEqual(bookingSlotOptions(twoLineInventory, '2026-12-10').map(slot => slot.id), [0, 104]);
    assert.deepEqual(bookingSlotOptions(twoLineInventory, '2026-12-12').map(slot => slot.id), [0, 104, 101]);
    assert.deepEqual(bookingSlotOptions(twoLineInventory, '2026-11-07').map(slot => slot.id), [0, 100]);
    assert.deepEqual(bookingSlotOptions(twoLineInventory, '2026-12-10',
        [{ id: 105, start_time: '13:30:00', is_override_only: true }]).map(slot => slot.id), [0, 104, 105]);

    const season = { ...seasons[0], inventory: twoLineInventory };
    assert.equal(calendarSlotFilter(season, season, 104, '13:00', '2026-12-10'), 104);
    assert.equal(calendarSlotFilter({ ...seasons[1], inventory: twoLineInventory }, season, 104, '13:00', '2026-12-10'), 104);
});

test('Create Booking keeps the matching override cell instead of its regular duplicate', () => {
    const season = seasons[0];
    const days = ['Sat 07', 'Mon 09'];
    const schedule = [
        { time: '13:00:00', slot_id: 100, days: {
            'Sat 07': { date: '2026-11-07', is_date_override: true },
            'Mon 09': { date: '2026-11-09', note: 'Override-only slot' },
        } },
        { time: '13:00:00', slot_id: 104, days: {
            'Sat 07': { date: '2026-11-07' },
            'Mon 09': { date: '2026-11-09' },
        } },
    ];
    for (const rows of [schedule, [...schedule].reverse()]) {
        const merged = mergeSeasonCalendars([{ season, calendar: { schedule: rows } }], days, season, true);
        assert.equal(merged.schedule[0].days['Sat 07'].slot_id, 100);
        assert.equal(merged.schedule[0].days['Mon 09'].slot_id, 104);
    }
});

test('calendar follows adjoining seasons without borrowing an overlapping season', () => {
    assert.deepEqual(calendarSeasonsForRange(seasons, seasons[0], '2026-12-26', '2027-01-01').map(s => s.id), [8]);
    assert.deepEqual(calendarSeasonsForRange(seasons, seasons[0], '2026-12-29', '2027-01-04').map(s => s.id), [8, 13]);
    assert.deepEqual(calendarSeasonsForRange(seasons, seasons[1], '2027-12-29', '2028-01-03').map(s => s.id), [13, 14]);
    assert.deepEqual(calendarSeasonsForRange(seasons, seasons[1], '2027-02-01', '2027-02-01').map(s => s.id), [13]);
    const januaryFirst = calendarSeasonsForRange(seasons, seasons[0], '2027-01-01', '2027-01-01');
    const januarySecond = calendarSeasonsForRange(seasons, seasons[0], '2027-01-02', '2027-01-02');
    assert.equal(calendarSeasonForDate(januaryFirst, seasons[0], '2027-01-01'), null);
    assert.equal(calendarSeasonForDate(januarySecond, seasons[0], '2027-01-02')?.id, 13);
    assert.equal(calendarSeasonForDate(seasons, null, '2027-01-01'), null);
    assert.equal(calendarSeasonForDate([seasons[3]], null, '2027-01-01')?.id, 16);
});

test('a gap anchors to the normal season timeline without becoming bookable', () => {
    const anchor = calendarAnchorSeasonForDate(seasons, '2027-01-01');
    assert.equal(anchor?.id, 8);
    assert.deepEqual(calendarSeasonsForRange(seasons, anchor, '2027-01-01', '2027-01-01'), []);

    const staffOnlyDateAnchor = calendarAnchorSeasonForDate(seasons, '2028-02-01');
    const candidates = calendarSeasonsForRange(seasons, staffOnlyDateAnchor, '2028-02-01', '2028-02-01');
    assert.equal(calendarSeasonForDate(candidates, null, '2028-02-01')?.id, 14);
});

test('merged cells retain the owning season and time-slot ids', () => {
    const days = ['Thu 31', 'Fri 01', 'Sat 02'];
    const cell = (date, status) => ({ date, status, slots: status === 'available' ? 8 : 0 });
    const result = mergeSeasonCalendars([
        { season: seasons[0], calendar: { schedule: [{
            time: '09:00:00', slot_id: 30, days: {
                'Thu 31': cell('2026-12-31', 'available'),
                'Fri 01': cell('2027-01-01', 'unavailable'),
                'Sat 02': cell('2027-01-02', 'unavailable'),
            },
        }] } },
        { season: seasons[1], calendar: { schedule: [{
            time: '09:00:00', slot_id: 41, days: {
                'Thu 31': cell('2026-12-31', 'unavailable'),
                'Fri 01': cell('2027-01-01', 'unavailable'),
                'Sat 02': cell('2027-01-02', 'available'),
            },
        }] } },
    ], days, seasons[0]);

    const row = result.schedule[0];
    assert.equal(row.days['Thu 31'].season_id, 8);
    assert.equal(row.days['Thu 31'].slot_id, 30);
    assert.equal(row.days['Fri 01'].status, 'unavailable');
    assert.equal(row.days['Fri 01'].season_id, undefined);
    assert.equal(row.days['Sat 02'].season_id, 13);
    assert.equal(row.days['Sat 02'].slot_id, 41);
});

test('one-season calendar keeps its existing status while annotating slot ownership', () => {
    const result = mergeSeasonCalendars([{ season: seasons[1], calendar: { schedule: [{
        time: '10:00:00', slot_id: 42, days: { 'Sat 02': {
            date: '2027-01-02', status: 'blocked_slot', note: 'Closed', slots: 0,
        } },
    }] } }], ['Sat 02'], seasons[1]);
    assert.equal(result.schedule[0].days['Sat 02'].status, 'blocked_slot');
    assert.equal(result.schedule[0].days['Sat 02'].slot_id, 42);
});

test('a date with no configured inventory stays unavailable instead of borrowing adjacent availability', () => {
    const days = ['Fri 01', 'Sat 02'];
    const result = mergeSeasonCalendars([
        { season: seasons[0], calendar: { schedule: [{
            time: '09:00:00', slot_id: 30, days: {
                'Fri 01': { date: '2027-01-01', status: 'unavailable', note: 'Outside season' },
                'Sat 02': { date: '2027-01-02', status: 'unavailable', note: 'Outside season' },
            },
        }] } },
        { season: seasons[1], calendar: { schedule: [{
            time: '10:00:00', slot_id: 41, days: {
                'Fri 01': { date: '2027-01-01', status: 'unavailable', note: 'Outside season' },
                'Sat 02': { date: '2027-01-02', status: 'available', slots: 8 },
            },
        }] } },
    ], days, seasons[0]);

    assert.equal(result.schedule.length, 2);
    assert.equal(result.schedule[0].days['Fri 01'].status, 'unavailable');
    assert.equal(result.schedule[0].days['Fri 01'].season_id, undefined);
    assert.equal(result.schedule[1].days['Sat 02'].season_id, 13);
    assert.equal(result.schedule[1].days['Sat 02'].slot_id, 41);
});

test('Edit keeps inclusive season dates regardless of timezone or list order', () => {
    const timeline = [...seasons].reverse();
    assert.equal(editSeasonForDate(timeline, 13, '2027-01-02')?.id, 13);
    assert.equal(editSeasonForDate(timeline, 8, '2027-01-02')?.id, 13);
    assert.equal(editSeasonForDate(timeline, 13, '2027-12-31')?.id, 13);
    assert.equal(editSeasonForDate(timeline, 16, '2027-01-02')?.id, 13);
    assert.equal(editSeasonForDate([seasons[1]], 13, '2027-01-01'), null);
    assert.equal(editSeasonForDate([{ ...seasons[1], start_date: '2027-01-02 00:00:00' }], null, '2027-01-02')?.id, 13);
});

test('Edit automatically corrects the opening day without changing other saved staff dates', () => {
    const inventory = id => ({ inventory_time_slots: [{ id, start_time: '11:30:00' }] });
    const staff = { ...seasons[3], inventory: inventory(97) };
    const standard = { ...seasons[1], inventory: inventory(62) };
    const list = [staff, standard];
    const open = (date, id = 16, slot = 97) => editBookingSelection(list, id, date, slot, '11:30:00');
    assert.deepEqual(open('2027-01-02'), { season: standard, slotId: 62, seasonChanged: true });
    assert.deepEqual(open('2027-01-02', 13, 62), { season: standard, slotId: 62, seasonChanged: false });
    assert.deepEqual(open('2027-01-03'), { season: staff, slotId: 97, seasonChanged: false });
    assert.equal(editBookingSelection(list, 16, '2027-01-02', 97, '15:30:00').slotId, undefined);
    assert.equal(editBookingSelection([seasons[0], standard], 8, '2027-01-03', 33, '11:30:00').season.id, 8);
    assert.equal(editSeasonForDate([...list, { ...standard, id: 18 }], 16, '2027-01-02'), staff);
});

import assert from "node:assert/strict";
import test from "node:test";
import {
  appendSpecialEventRelocations,
  canConfirmSpecialEventReallocation,
  createBookingFormData,
  createDefaultSpecialEventReallocationChoices,
  findSpecialEventRelocationConflict,
  formatSpecialEventCandidate,
  shouldShowBookingConflict,
  createSpecialEventReallocationState,
} from "./specialEventReallocationUi.js";

const sameSlot = {
  resource_ids: [4],
  start_date: "2027-08-12",
  end_date: "2027-08-12",
  start_time: "09:00",
  end_time: "10:00",
};

test("serializes booking fields and selected relocation candidates for Laravel", () => {
  const payload = createBookingFormData({
    resource_id: 3,
    resource_ids: [3, 4],
    purpose: "",
  });
  appendSpecialEventRelocations(
    payload,
    {
      relocation_month: "2027-08",
      affected_special_events: [{ booking_id: 9 }],
    },
    {
      9: {
        ...sameSlot,
        resource_ids: [7],
        relocation_month: "2027-08",
      },
    },
  );

  assert.deepEqual([...payload.entries()], [
    ["resource_id", "3"],
    ["resource_ids[0]", "3"],
    ["resource_ids[1]", "4"],
    ["special_event_relocation_month", "2027-08"],
    ["special_event_relocations[0][booking_id]", "9"],
    ["special_event_relocations[0][resource_ids][0]", "7"],
    ["special_event_relocations[0][start_date]", "2027-08-12"],
    ["special_event_relocations[0][end_date]", "2027-08-12"],
    ["special_event_relocations[0][start_time]", "09:00"],
    ["special_event_relocations[0][end_time]", "10:00"],
    ["special_event_relocations[0][relocation_month]", "2027-08"],
  ]);
});

test("requires a valid candidate choice for every affected special event", () => {
  const plan = {
    can_proceed: true,
    affected_special_events: [
      { booking_id: 1, candidates: [sameSlot] },
      { booking_id: 2, candidates: [sameSlot] },
    ],
  };

  assert.equal(canConfirmSpecialEventReallocation(plan, { 1: sameSlot }), false);
  assert.equal(
    canConfirmSpecialEventReallocation(
      plan,
      {
        1: sameSlot,
        2: { ...sameSlot, resource_ids: [5] },
      },
    ),
    true,
  );
  assert.equal(
    canConfirmSpecialEventReallocation(
      plan,
      { 1: sameSlot, 2: sameSlot },
      [{ resource_id: 4, buffer_minutes: 0 }],
    ),
    false,
  );
  assert.equal(
    canConfirmSpecialEventReallocation(
      { ...plan, can_proceed: false },
      { 1: sameSlot, 2: sameSlot },
    ),
    false,
  );
  assert.equal(
    canConfirmSpecialEventReallocation(
      {
        ...plan,
        affected_special_events: [
          ...plan.affected_special_events,
          { booking_id: 3, candidates: [] },
        ],
      },
      { 1: sameSlot, 2: sameSlot },
    ),
    false,
  );
});

test("identifies candidate conflicts with another special event's current pick", () => {
  const events = [
    { booking_id: 1, name: "Festival" },
    { booking_id: 2, name: "Community meeting" },
  ];
  const conflict = findSpecialEventRelocationConflict(
    { ...sameSlot, start_time: "10:15", end_time: "11:00" },
    2,
    events,
    { 1: sameSlot },
    [{ resource_id: 4, buffer_minutes: 30 }],
  );

  assert.equal(conflict?.booking_id, 1);
  assert.equal(
    findSpecialEventRelocationConflict(
      { ...sameSlot, resource_ids: [5] },
      2,
      events,
      { 1: sameSlot },
      [],
    ),
    null,
  );
});

test("formats candidate dates, 12-hour times, resource, and default note", () => {
  const candidate = {
    start_date: "2027-01-21",
    end_date: "2027-01-21",
    start_time: "07:00:00",
    end_time: "17:00:00",
    resource_name: "Municipal Gymnasium",
    is_default: true,
    relocation_month: "2027-01",
  };
  assert.equal(
    formatSpecialEventCandidate(candidate, {
      original: { start_date: "2026-12-21" },
    }),
    "Jan 21, 2027, 7:00 AM to 5:00 PM, Municipal Gymnasium (same date and time next month)",
  );
  assert.match(
    formatSpecialEventCandidate(
      { ...candidate, date_adjusted: true },
      { original: { start_date: "2027-01-31" } },
    ),
    /\(date adjusted\)$/,
  );
});

test("preselects each default candidate and hides the conflict message for admins", () => {
  const defaultCandidate = { ...sameSlot, is_default: true };
  const plan = {
    relocation_month: "2027-08",
    affected_special_events: [
      {
        booking_id: 6,
        candidates: [{ ...sameSlot }, defaultCandidate],
      },
    ],
  };

  assert.deepEqual(createDefaultSpecialEventReallocationChoices(plan), {
    6: defaultCandidate,
  });
  assert.equal(shouldShowBookingConflict(true, true, plan), false);
  assert.equal(shouldShowBookingConflict(true, false, plan), true);
  assert.equal(shouldShowBookingConflict(true, true, null), true);
});

test("stale placement responses reopen with refreshed default choices and exact notice", () => {
  const candidate = { ...sameSlot, is_default: true };
  const state = createSpecialEventReallocationState({
    type: "needs_reallocation",
    message: "That place is no longer available. Please choose again.",
    plan: {
      relocation_month: "2027-09",
      affected_special_events: [
        { booking_id: 12, candidates: [candidate] },
      ],
    },
  });

  assert.equal(state.relocationMonth, "2027-09");
  assert.equal(state.notice, "That place is no longer available. Please choose again.");
  assert.deepEqual(state.choices, { 12: candidate });
});

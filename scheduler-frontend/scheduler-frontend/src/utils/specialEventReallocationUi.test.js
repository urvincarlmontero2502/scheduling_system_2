import assert from "node:assert/strict";
import test from "node:test";
import {
  appendSpecialEventRelocations,
  canConfirmSpecialEventReallocation,
  createBookingFormData,
  findSpecialEventRelocationConflict,
  formatSpecialEventCandidate,
  groupSpecialEventCandidates,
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
    vehicle_durations: [{ resource_id: 4, duration_minutes: 90 }],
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
    ["vehicle_durations[0][resource_id]", "4"],
    ["vehicle_durations[0][duration_minutes]", "90"],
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
  const selections = {
    1: sameSlot,
    2: { ...sameSlot, resource_ids: [5] },
  };

  assert.equal(canConfirmSpecialEventReallocation(plan, { 1: sameSlot }), false);
  assert.equal(canConfirmSpecialEventReallocation(plan, selections), false);
  assert.equal(
    canConfirmSpecialEventReallocation(
      plan,
      selections,
      [],
      "Urgent community event",
    ),
    true,
  );
  assert.equal(
    canConfirmSpecialEventReallocation(
      plan,
      { 1: sameSlot, 2: sameSlot },
      [{ resource_id: 4, buffer_minutes: 0 }],
      "Urgent community event",
    ),
    false,
  );
  assert.equal(
    canConfirmSpecialEventReallocation(
      { ...plan, can_proceed: false },
      { 1: sameSlot, 2: sameSlot },
      [],
      "Urgent community event",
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
      [],
      "Urgent community event",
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

test("formats candidate dates, 12-hour times, resource, and day movement", () => {
  const candidate = {
    start_date: "2026-12-22",
    end_date: "2026-12-22",
    start_time: "07:00:00",
    end_time: "17:00:00",
    resource_name: "Municipal Gymnasium",
    days_moved: 1,
  };
  assert.equal(
    formatSpecialEventCandidate(candidate),
    "Dec 22, 2026, 7:00 AM to 5:00 PM, Municipal Gymnasium (1 day later)",
  );
  assert.match(
    formatSpecialEventCandidate({
      ...candidate,
      start_date: "2027-02-28",
      date_adjusted: true,
      days_moved: 28,
    }),
    /\(date adjusted, 28 days later\)$/,
  );
});

test("groups suggestions by their section and leaves every choice unselected", () => {
  const candidates = [
    { ...sameSlot, group: "other_resources" },
    { ...sameSlot, start_date: "2027-08-13", group: "same_month" },
    { ...sameSlot, start_date: "2027-09-12", group: "same_date_next_month" },
  ];
  const groups = groupSpecialEventCandidates(candidates);
  assert.deepEqual(groups.map(({ label }) => label), [
    "Same month, other dates",
    "Same date next month",
    "Other resources",
  ]);
  assert.equal(groups[0].candidates[0], candidates[1]);
  assert.equal(groups[1].candidates[0], candidates[2]);
  assert.equal(groups[2].candidates[0], candidates[0]);
  const plan = {
    affected_special_events: [{ booking_id: 6, candidates }],
  };
  assert.equal(shouldShowBookingConflict(true, true, plan), false);
  assert.equal(shouldShowBookingConflict(true, false, { affected_special_events: [] }), true);
  assert.equal(shouldShowBookingConflict(true, true, null), true);
});

test("stale placement responses reopen with no choices and the exact notice", () => {
  const candidate = { ...sameSlot, group: "same_month" };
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
  assert.deepEqual(state.choices, {});
  assert.deepEqual(
    state.plan.affected_special_events[0].candidates,
    [candidate],
  );
});

import assert from "node:assert/strict";
import test from "node:test";
import {
  appendSpecialEventRelocations,
  canConfirmSpecialEventReallocation,
  createBookingFormData,
  findSpecialEventRelocationConflict,
  formatSpecialEventCandidate,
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
    { affected_special_events: [{ booking_id: 9 }] },
    {
      9: {
        ...sameSlot,
        resource_ids: [7],
      },
    },
  );

  assert.deepEqual([...payload.entries()], [
    ["resource_id", "3"],
    ["resource_ids[0]", "3"],
    ["resource_ids[1]", "4"],
    ["special_event_relocations[0][booking_id]", "9"],
    ["special_event_relocations[0][resource_ids][0]", "7"],
    ["special_event_relocations[0][start_date]", "2027-08-12"],
    ["special_event_relocations[0][end_date]", "2027-08-12"],
    ["special_event_relocations[0][start_time]", "09:00"],
    ["special_event_relocations[0][end_time]", "10:00"],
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

test("formats candidate ranking fields and destination for the radio label", () => {
  assert.equal(
    formatSpecialEventCandidate(
      {
        ...sameSlot,
        start_time: "10:00",
        end_time: "11:00",
        days_moved: 0,
        resource_changed: true,
        minutes_moved: 60,
        resources: [{ name: "Alternate Gym" }],
      },
      { original: { start_date: "2027-08-12" } },
    ),
    "Same day, different resource (Alternate Gym), 60 minutes moved, 2027-08-12 10:00–11:00",
  );
});

import assert from "node:assert/strict";
import test from "node:test";
import {
  canApplyPriorityEvent,
  findPlacementConflict,
  getApplyConflict,
  getPreviewStatusLabel,
  getPriorityEventCounts,
  getUndoConflict,
  placementsConflict,
  validatePriorityEventForm,
} from "./priorityEventsUi.js";

const validForm = {
  resource_ids: [4],
  start_date: "2027-08-12",
  end_date: "2027-08-12",
  start_time: "08:00",
  end_time: "17:00",
  reason: "Official visit",
  mode: "auto",
};

test("validates required fields and rejects an event that ends before it starts", () => {
  assert.deepEqual(validatePriorityEventForm({}), {
    resource_ids: "Select at least one resource.",
    start_date: "Choose a start date.",
    end_date: "Choose an end date.",
    start_time: "Choose a start time.",
    end_time: "Choose an end time.",
    reason: "Enter a reason for the priority event.",
  });
  assert.deepEqual(validatePriorityEventForm(validForm), {});
  assert.equal(
    validatePriorityEventForm({
      ...validForm,
      end_time: "08:00",
    }).end_time,
    "The event must end after it starts.",
  );
  assert.equal(
    validatePriorityEventForm({
      ...validForm,
      end_date: "2027-08-11",
    }).end_date,
    "The end date must be on or after the start date.",
  );
});

test("exposes all four preview statuses and their summary counts", () => {
  const plan = {
    items: [
      { status: "planned" },
      { status: "needs_review" },
      { status: "needs_decision" },
      { status: "unplaced" },
    ],
  };
  assert.deepEqual(
    plan.items.map((item) => getPreviewStatusLabel(item.status)),
    ["Planned", "Needs review", "Needs decision", "Unplaced"],
  );
  assert.deepEqual(getPriorityEventCounts(plan), {
    planned: 1,
    needs_review: 1,
    needs_decision: 1,
    unplaced: 1,
  });
});

test("prevents a review candidate from overlapping another current pick", () => {
  const resources = [{ resource_id: 8, buffer_minutes: 30 }];
  const picked = {
    resource_ids: [8],
    start_date: "2027-08-12",
    end_date: "2027-08-12",
    start_time: "09:00",
    end_time: "10:00",
  };
  const candidate = {
    resource_ids: [8],
    start_date: "2027-08-12",
    end_date: "2027-08-12",
    start_time: "10:15",
    end_time: "11:00",
  };
  assert.equal(placementsConflict(picked, candidate, resources), true);

  const plan = {
    mode: "review",
    items: [
      { booking_id: 1, status: "needs_review" },
      { booking_id: 2, status: "needs_review" },
    ],
  };
  const conflict = findPlacementConflict(
    candidate,
    2,
    plan,
    { 1: picked },
    {},
    resources,
  );
  assert.equal(conflict.booking_id, 1);
});

test("keeps Apply disabled until review picks and every special-event decision are complete", () => {
  const candidate = {
    resource_ids: [8],
    start_date: "2027-08-12",
    end_date: "2027-08-12",
    start_time: "09:00",
    end_time: "10:00",
  };
  const specialCandidate = {
    resource_ids: [9],
    start_date: "2027-08-12",
    end_date: "2027-08-12",
    start_time: "09:00",
    end_time: "10:00",
  };
  const plan = {
    mode: "review",
    can_apply: false,
    blockers: [],
    items: [
      { booking_id: 1, status: "needs_review" },
      {
        booking_id: 2,
        status: "needs_decision",
        candidates: [specialCandidate],
      },
    ],
  };
  assert.equal(canApplyPriorityEvent(plan, {}, {}, []), false);
  assert.equal(
    canApplyPriorityEvent(plan, { 1: candidate }, {}, []),
    false,
  );
  assert.equal(
    canApplyPriorityEvent(
      plan,
      { 1: candidate },
      { 2: "relocate" },
      [],
    ),
    false,
  );
  assert.equal(
    canApplyPriorityEvent(
      plan,
      { 1: candidate, 2: specialCandidate },
      { 2: "relocate" },
      [],
    ),
    true,
  );
  assert.equal(
    canApplyPriorityEvent(
      plan,
      { 1: candidate },
      { 2: "keep" },
      [],
    ),
    true,
  );
});

test("surfaces the refreshed plan and no-save message from an apply 409", () => {
  const refreshedPlan = { mode: "review", items: [{ booking_id: 2 }] };
  assert.deepEqual(
    getApplyConflict({
      response: {
        status: 409,
        data: { message: "Availability changed.", plan: refreshedPlan },
      },
    }),
    {
      message: "Availability changed.",
      plan: refreshedPlan,
      nothingSaved: true,
    },
  );
  assert.equal(getApplyConflict({ response: { status: 500 } }), null);
});

test("returns undo blockers and whether the restorable-only action is available", () => {
  assert.deepEqual(
    getUndoConflict({
      response: {
        status: 409,
        data: {
          message: "Original slots are occupied.",
          blockers: [{ booking_id: 12, reason: "original_slot_taken" }],
          restorable_booking_ids: [13],
          can_restore_available_only: true,
        },
      },
    }),
    {
      message: "Original slots are occupied.",
      blockers: [{ booking_id: 12, reason: "original_slot_taken" }],
      restorableBookingIds: [13],
      canRestoreAvailableOnly: true,
    },
  );
});

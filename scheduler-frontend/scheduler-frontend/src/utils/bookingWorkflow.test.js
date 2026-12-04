import assert from "node:assert/strict";
import test from "node:test";
import {
  DEFAULT_BOOKINGS_TAB,
  getBookingEmptyMessage,
  getBookingWorkflowStats,
  isDisplacedBooking,
  shouldShowNeedsAttentionBanner,
  sortConfirmedBookingsUpcomingFirst,
} from "./bookingWorkflow.js";

test("defaults the bookings page to Confirmed", () => {
  assert.equal(DEFAULT_BOOKINGS_TAB, "approved");
});

test("counts confirmed dates and displaced bookings for workflow stats", () => {
  const bookings = [
    { status: "confirmed", start_date: "2026-12-04", end_date: "2026-12-04" },
    { status: "approved", start_date: "2026-12-03", end_date: "2026-12-05" },
    { status: "confirmed", start_date: "2026-12-06", end_date: "2026-12-06" },
    {
      status: "pending",
      priority_decision: "displaced_by_higher_tier_booking",
      displaced_at: "2026-12-04T10:00:00+08:00",
    },
    { status: "pending", priority_decision: "regular_priority" },
  ];

  assert.deepEqual(
    getBookingWorkflowStats(bookings, new Date(2026, 11, 4)),
    { today: 2, upcoming: 1, needsAttention: 1, displacedThisMonth: 1 },
  );
  assert.equal(isDisplacedBooking(bookings[3]), true);
  assert.equal(isDisplacedBooking(bookings[4]), false);
  assert.equal(
    isDisplacedBooking({
      status: "pending",
      priority_decision: "displaced_by_priority_booking",
    }),
    true,
  );
});

test("shows the needs-attention banner only when displaced bookings exist", () => {
  assert.equal(shouldShowNeedsAttentionBanner(0), false);
  assert.equal(shouldShowNeedsAttentionBanner(2), true);
});

test("returns specific positive empty-state copy for each tab", () => {
  assert.equal(
    getBookingEmptyMessage("pending"),
    "All bookings are confirmed automatically. Nothing needs your attention.",
  );
  assert.equal(getBookingEmptyMessage("approved"), "No confirmed bookings.");
  assert.equal(getBookingEmptyMessage("rejected"), "No cancelled bookings.");
  assert.equal(getBookingEmptyMessage("all"), "No bookings to show.");
});

test("sorts upcoming confirmed bookings before past bookings", () => {
  const bookings = [
    { id: 1, start_date: "2026-12-02" },
    { id: 2, start_date: "2026-12-06" },
    { id: 3, start_date: "2026-12-05" },
  ];

  assert.deepEqual(
    sortConfirmedBookingsUpcomingFirst(bookings, new Date(2026, 11, 4)).map(
      ({ id }) => id,
    ),
    [3, 2, 1],
  );
});

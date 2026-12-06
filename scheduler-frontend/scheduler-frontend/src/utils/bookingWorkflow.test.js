import assert from "node:assert/strict";
import test from "node:test";
import {
  DEFAULT_BOOKINGS_TAB,
  getBookingEmptyMessage,
  getBookingWorkflowStats,
  isDisplacedBooking,
} from "./bookingWorkflow.js";

test("defaults the bookings page to All", () => {
  assert.equal(DEFAULT_BOOKINGS_TAB, "all");
});

test("counts confirmed bookings for today and upcoming workflow stats", () => {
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
    { today: 2, upcoming: 1 },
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

test("returns specific empty-state copy for each resource filter", () => {
  assert.equal(getBookingEmptyMessage("facility"), "No facility bookings to show.");
  assert.equal(getBookingEmptyMessage("vehicle"), "No vehicle bookings to show.");
  assert.equal(getBookingEmptyMessage("all"), "No bookings to show.");
});

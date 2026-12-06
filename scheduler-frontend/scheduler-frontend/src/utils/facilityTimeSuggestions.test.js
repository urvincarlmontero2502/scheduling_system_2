import assert from "node:assert/strict";
import test from "node:test";
import { getFacilityTimeSuggestions } from "./facilityTimeSuggestions.js";

const facility = { resource_id: 7, buffer_minutes: 30 };

const makeBooking = (date) => ({
  resource_id: 7,
  status: "confirmed",
  start_date: date,
  end_date: date,
  start_time: "08:00",
  end_time: "17:00",
});

test("shows up to five available dates in the early conflict warning", () => {
  const conflict = makeBooking("2026-12-15");
  const suggestions = getFacilityTimeSuggestions({
    bookings: [conflict],
    facilities: [facility],
    conflict,
    startDate: "2026-12-15",
    endDate: "2026-12-15",
    startTime: "08:00",
    endTime: "17:00",
  });

  assert.deepEqual(
    suggestions.map((suggestion) => suggestion.start_time.slice(0, 10)),
    [
      "2026-12-16",
      "2026-12-17",
      "2026-12-18",
      "2026-12-19",
      "2026-12-20",
    ],
  );
});

test("skips conflicting dates while filling the suggestion list", () => {
  const conflict = makeBooking("2026-12-15");
  const suggestions = getFacilityTimeSuggestions({
    bookings: [
      conflict,
      makeBooking("2026-12-16"),
      makeBooking("2026-12-18"),
    ],
    facilities: [facility],
    conflict,
    startDate: "2026-12-15",
    endDate: "2026-12-15",
    startTime: "08:00",
    endTime: "17:00",
  });

  assert.deepEqual(
    suggestions.map((suggestion) => suggestion.start_time.slice(0, 10)),
    [
      "2026-12-17",
      "2026-12-19",
      "2026-12-20",
      "2026-12-21",
      "2026-12-22",
    ],
  );
});

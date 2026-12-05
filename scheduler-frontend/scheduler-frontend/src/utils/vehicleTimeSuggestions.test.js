import test from "node:test";
import assert from "node:assert/strict";
import { getVehicleTimeSuggestions } from "./vehicleTimeSuggestions.js";

test("suggests the next date at the same time when every selected vehicle is busy", () => {
  const suggestions = getVehicleTimeSuggestions({
    vehicles: [
      { resource_id: 1, buffer_minutes: 30 },
      { resource_id: 2, buffer_minutes: 30 },
    ],
    bookings: [
      {
        resource_id: 1,
        status: "confirmed",
        start_date: "2027-08-11",
        end_date: "2027-08-11",
        start_time: "08:00",
        end_time: "17:00",
      },
      {
        resource_id: 2,
        status: "confirmed",
        start_date: "2027-08-12",
        end_date: "2027-08-12",
        start_time: "08:00",
        end_time: "17:00",
      },
    ],
    startDate: "2027-08-11",
    endDate: "2027-08-11",
    startTime: "08:00",
    endTime: "17:00",
  });

  assert.deepEqual(suggestions, [
    {
      start_time: "2027-08-13 08:00:00",
      end_time: "2027-08-13 17:00:00",
      label: "Another day, same time",
    },
  ]);
});

test("suggests a later same-day time after a conflicting booking ends", () => {
  const suggestions = getVehicleTimeSuggestions({
    vehicles: [{ resource_id: 1, buffer_minutes: 30 }],
    bookings: [
      {
        resource_id: 1,
        status: "confirmed",
        start_date: "2027-08-11",
        end_date: "2027-08-11",
        start_time: "08:00",
        end_time: "10:00",
      },
    ],
    startDate: "2027-08-11",
    endDate: "2027-08-11",
    startTime: "08:00",
    endTime: "09:00",
  });

  assert.equal(suggestions[0].start_time, "2027-08-11 10:30:00");
  assert.equal(suggestions[0].end_time, "2027-08-11 11:30:00");
  assert.equal(suggestions[0].label, "Same date, later time");
});

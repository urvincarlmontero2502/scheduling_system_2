import assert from "node:assert/strict";
import test from "node:test";
import {
  calculateDailyBookingEstimate,
  calculateFacilityBookingEstimate,
  calculateVehicleBookingEstimate,
} from "./resourcePricing.js";

test("calculates a facility estimate using inclusive booked days", () => {
  assert.deepEqual(
    calculateDailyBookingEstimate("2026-11-19", "2026-11-21", 12500),
    {
      billableDays: 3,
      dailyRate: 12500,
      total: 37500,
    },
  );
});

test("keeps the booked-day count when a facility rate is not configured", () => {
  assert.deepEqual(
    calculateDailyBookingEstimate("2026-11-19", "2026-11-20", null),
    {
      billableDays: 2,
      dailyRate: null,
      total: null,
    },
  );
});

test("rejects an invalid or reversed facility date range", () => {
  assert.equal(calculateDailyBookingEstimate("2026-11-21", "2026-11-19", 12500), null);
  assert.equal(calculateDailyBookingEstimate("not-a-date", "2026-11-20", 12500), null);
});

test("aggregates saved daily rates and totals for every requested facility", () => {
  assert.deepEqual(
    calculateFacilityBookingEstimate({
      start_date: "2026-11-19",
      end_date: "2026-11-21",
      resource_names: ["Municipal Hall", "Conference Room"],
      facilities: [
        {
          resource_id: 1,
          name: "Municipal Hall",
          price_per_day: 150,
          pivot: { price_per_day: 125 },
        },
        {
          resource_id: 2,
          name: "Conference Room",
          pivot: { price_per_day: 75 },
        },
      ],
    }),
    {
      billableDays: 3,
      dailyRate: 200,
      total: 600,
      resourceEstimates: [
        { name: "Municipal Hall", dailyRate: 125, total: 375 },
        { name: "Conference Room", dailyRate: 75, total: 225 },
      ],
    },
  );
});

test("does not report an incomplete multi-facility total", () => {
  const estimate = calculateFacilityBookingEstimate({
    start_date: "2026-11-19",
    end_date: "2026-11-20",
    price_per_day: 125,
    resource_id: 1,
    facilities: [
      { resource_id: 1, name: "Municipal Hall", pivot: { price_per_day: 125 } },
      { resource_id: 2, name: "Conference Room" },
    ],
  });

  assert.equal(estimate.dailyRate, null);
  assert.equal(estimate.total, null);
  assert.deepEqual(estimate.resourceEstimates, [
    { name: "Municipal Hall", dailyRate: 125, total: 250 },
    { name: "Conference Room", dailyRate: null, total: null },
  ]);
});

test("uses a saved vehicle duration instead of the full booking time range", () => {
  assert.deepEqual(
    calculateVehicleBookingEstimate(
      {
        start_date: "2026-11-19",
        end_date: "2026-11-19",
        start_time: "08:00",
        end_time: "17:00",
      },
      {
        resource_id: 7,
        price_per_hour: 600,
        duration_minutes: 90,
      },
    ),
    {
      durationMinutes: 90,
      billableHours: 2,
      total: 1200,
    },
  );
});

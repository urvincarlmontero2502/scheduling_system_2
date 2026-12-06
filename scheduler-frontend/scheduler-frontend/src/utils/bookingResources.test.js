import assert from "node:assert/strict";
import test from "node:test";
import {
  getBookingResourceIds,
  getBookingResourceNames,
  getBookingResourceType,
} from "./bookingResources.js";

test("uses facility records when generic resource names are unavailable", () => {
  const booking = {
    resource_names: [],
    facilities: [
      { resource_id: 7, name: "Municipal Hall" },
      { resource_id: 9, name: "Conference Room" },
    ],
  };

  assert.deepEqual(getBookingResourceNames(booking), [
    "Municipal Hall",
    "Conference Room",
  ]);
  assert.deepEqual(getBookingResourceIds(booking), ["7", "9"]);
});

<<<<<<< HEAD
test("includes both resource types when generic resource names are unavailable", () => {
  const booking = {
    facilities: [{ resource_id: 7, name: "Municipal Hall" }],
    vehicles: [{ resource_id: 12, name: "Utility Van" }],
  };

  assert.deepEqual(getBookingResourceNames(booking), [
    "Municipal Hall",
    "Utility Van",
  ]);
});

test("identifies booking resource types from explicit fields and attached resources", () => {
  assert.equal(getBookingResourceType({ resource_type: "Vehicle" }), "vehicle");
  assert.equal(getBookingResourceType({ item_type: "Facility" }), "facility");
  assert.equal(
    getBookingResourceType({ resource: { type: "utility vehicle" } }),
    "vehicle",
  );
  assert.equal(getBookingResourceType({ vehicles: [{ id: 1 }] }), "vehicle");
  assert.equal(getBookingResourceType({ facilities: [{ id: 2 }] }), "facility");
  assert.equal(getBookingResourceType({}), "");
});

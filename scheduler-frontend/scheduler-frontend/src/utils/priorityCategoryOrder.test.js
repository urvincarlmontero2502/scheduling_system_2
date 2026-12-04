import assert from "node:assert/strict";
import test from "node:test";
import { sortPriorityCategories } from "./priorityCategoryOrder.js";

test("sorts alphabetically without tier or sort order and keeps the facility fallback last", () => {
  const categories = [
    { slug: "personal-other", name: "Personal/other", tier: 1, sort_order: 1 },
    { slug: "meeting", name: "Meeting", tier: 4, sort_order: 11 },
    { slug: "emergency", name: "Emergency", tier: 3, sort_order: 8 },
    { slug: "gad", name: "GAD activity", tier: 2, sort_order: 3 },
  ];

  assert.deepEqual(
    sortPriorityCategories(categories).map(({ slug }) => slug),
    ["emergency", "gad", "meeting", "personal-other"],
  );
});

test("keeps the vehicle fallback last", () => {
  const categories = [
    { slug: "personal-other-vehicle", name: "Personal / other vehicle use" },
    { slug: "personal-other-vehicle-use", name: "Personal / other vehicle use" },
    { slug: "official-event-transport", name: "Official event transport" },
    { slug: "gad-activity-transport", name: "GAD activity transport" },
  ];

  assert.deepEqual(
    sortPriorityCategories(categories).map(({ slug }) => slug),
    [
      "gad-activity-transport",
      "official-event-transport",
      "personal-other-vehicle-use",
      "personal-other-vehicle",
    ],
  );
});

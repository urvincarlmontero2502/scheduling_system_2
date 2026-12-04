import assert from "node:assert/strict";
import test from "node:test";
import {
  filterPriorityCategoriesByType,
  getChangedPriorityCategories,
  isPriorityCategoryFallback,
  isPriorityTierValid,
  restorePriorityCategories,
} from "./priorityTiers.js";

const categories = [
  { id: 1, slug: "personal-other", applies_to: "facility", tier: 4 },
  { id: 2, slug: "emergency-response-transport", applies_to: "vehicle", tier: 1 },
];

test("filters categories for the selected facility or vehicle tab", () => {
  assert.deepEqual(
    filterPriorityCategoriesByType(categories, "facility").map(({ id }) => id),
    [1],
  );
  assert.deepEqual(
    filterPriorityCategoriesByType(categories, "vehicle").map(({ id }) => id),
    [2],
  );
});

test("tracks tier edits and emits only changed category ids and tiers", () => {
  assert.deepEqual(getChangedPriorityCategories(categories, categories), []);

  const edited = categories.map((category) =>
    category.id === 1 ? { ...category, tier: 3 } : category,
  );
  assert.deepEqual(
    getChangedPriorityCategories(edited, categories).map(({ id, tier }) => ({
      id,
      tier,
    })),
    [{ id: 1, tier: 3 }],
  );
});

test("accepts only integer tiers from 1 through 4", () => {
  assert.equal(isPriorityTierValid({ tier: 1 }), true);
  assert.equal(isPriorityTierValid({ tier: 4 }), true);
  assert.equal(isPriorityTierValid({ tier: 0 }), false);
  assert.equal(isPriorityTierValid({ tier: 5 }), false);
  assert.equal(isPriorityTierValid({ tier: 2.5 }), false);
  assert.equal(isPriorityTierValid({ tier: "" }), false);
});

test("identifies each resource's fallback category", () => {
  assert.equal(isPriorityCategoryFallback(categories[0]), true);
  assert.equal(isPriorityCategoryFallback(categories[1]), false);
  assert.equal(
    isPriorityCategoryFallback({
      slug: "personal-other-vehicle",
      applies_to: "vehicle",
      tier: 4,
    }),
    true,
  );
  assert.equal(
    isPriorityCategoryFallback({
      slug: "personal-other-vehicle-use",
      applies_to: "vehicle",
      tier: 4,
    }),
    false,
  );
});

test("restores saved category values after draft edits", () => {
  const saved = restorePriorityCategories(categories);
  const edited = saved.map((category) => ({ ...category, tier: 2 }));
  const discarded = restorePriorityCategories(categories);

  assert.equal(edited[0].tier, 2);
  assert.equal(discarded[0].tier, 4);
  assert.notStrictEqual(discarded, categories);
});

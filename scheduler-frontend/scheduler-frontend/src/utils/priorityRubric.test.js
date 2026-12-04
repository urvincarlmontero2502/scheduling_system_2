import assert from "node:assert/strict";
import test from "node:test";
import {
  calculatePriorityCategoryTotal,
  filterPriorityCategoriesByType,
  getChangedPriorityCategories,
  isPriorityCategoryScoreValid,
  restorePriorityCategories,
} from "./priorityRubric.js";

const categories = [
  {
    id: 1,
    applies_to: "facility",
    safety_score: 1,
    mandated_score: 2,
    time_sensitivity_score: 3,
    people_affected_score: 4,
  },
  {
    id: 2,
    applies_to: "vehicle",
    safety_score: 2,
    mandated_score: 2,
    time_sensitivity_score: 2,
    people_affected_score: 2,
  },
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

test("tracks changed categories and shows no pending changes until an edit", () => {
  assert.deepEqual(getChangedPriorityCategories(categories, categories), []);

  const edited = categories.map((category) =>
    category.id === 1 ? { ...category, safety_score: 5 } : category,
  );
  assert.deepEqual(
    getChangedPriorityCategories(edited, categories).map(({ id }) => id),
    [1],
  );
});

test("calculates totals from the current values and rejects invalid scores", () => {
  const edited = { ...categories[0], safety_score: 5 };
  assert.equal(calculatePriorityCategoryTotal(edited), 14);
  assert.equal(isPriorityCategoryScoreValid(edited), true);
  assert.equal(
    isPriorityCategoryScoreValid({ ...edited, mandated_score: 5.5 }),
    false,
  );
  assert.equal(
    isPriorityCategoryScoreValid({ ...edited, people_affected_score: 6 }),
    false,
  );
  assert.equal(
    calculatePriorityCategoryTotal({ ...edited, people_affected_score: "" }),
    null,
  );
});

test("restores the saved category values after draft edits", () => {
  const saved = restorePriorityCategories(categories);
  const edited = saved.map((category) => ({
    ...category,
    safety_score: 5,
  }));
  const discarded = restorePriorityCategories(categories);

  assert.equal(edited[0].safety_score, 5);
  assert.equal(discarded[0].safety_score, 1);
  assert.notStrictEqual(discarded, categories);
});

export const PRIORITY_SCORE_FIELDS = [
  "safety_score",
  "mandated_score",
  "time_sensitivity_score",
  "people_affected_score",
];

export function filterPriorityCategoriesByType(categories, type) {
  return categories.filter((category) => category.applies_to === type);
}

export function calculatePriorityCategoryTotal(category) {
  if (!isPriorityCategoryScoreValid(category)) return null;

  return PRIORITY_SCORE_FIELDS.reduce(
    (total, field) => total + category[field],
    0,
  );
}

export function isPriorityCategoryScoreValid(category) {
  return PRIORITY_SCORE_FIELDS.every(
    (field) =>
      Number.isInteger(category[field]) &&
      category[field] >= 0 &&
      category[field] <= 5,
  );
}

export function getChangedPriorityCategories(categories, savedCategories) {
  const savedById = new Map(
    savedCategories.map((category) => [category.id, category]),
  );

  return categories.filter((category) => {
    const savedCategory = savedById.get(category.id);
    return (
      savedCategory &&
      PRIORITY_SCORE_FIELDS.some(
        (field) => category[field] !== savedCategory[field],
      )
    );
  });
}

export function restorePriorityCategories(categories) {
  return categories.map((category) => ({ ...category }));
}

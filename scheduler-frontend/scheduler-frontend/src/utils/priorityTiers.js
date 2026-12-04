const FALLBACK_CATEGORY_SLUGS = {
  facility: "personal-other",
  vehicle: "personal-other-vehicle-use",
};

export function filterPriorityCategoriesByType(categories, type) {
  return categories.filter((category) => category.applies_to === type);
}

export function isPriorityCategoryFallback(category) {
  return category.slug === FALLBACK_CATEGORY_SLUGS[category.applies_to];
}

export function isPriorityTierValid(category) {
  return Number.isInteger(category.tier) && category.tier >= 1 && category.tier <= 4;
}

export function getChangedPriorityCategories(categories, savedCategories) {
  const savedById = new Map(
    savedCategories.map((category) => [category.id, category]),
  );

  return categories.filter((category) => {
    const savedCategory = savedById.get(category.id);
    return savedCategory && category.tier !== savedCategory.tier;
  });
}

export function restorePriorityCategories(categories) {
  return categories.map((category) => ({ ...category }));
}

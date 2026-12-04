const FALLBACK_CATEGORY_SLUGS = new Set([
  "personal-other",
  "personal-other-vehicle-use",
]);

export function sortPriorityCategories(categories) {
  return [...categories].sort((left, right) => {
    const leftIsFallback = FALLBACK_CATEGORY_SLUGS.has(left.slug);
    const rightIsFallback = FALLBACK_CATEGORY_SLUGS.has(right.slug);

    if (leftIsFallback !== rightIsFallback) {
      return Number(leftIsFallback) - Number(rightIsFallback);
    }

    return String(left.name).localeCompare(String(right.name), undefined, {
      sensitivity: "base",
    });
  });
}

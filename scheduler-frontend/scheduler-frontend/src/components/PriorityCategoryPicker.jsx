import { useEffect, useRef, useState } from "react";

export default function PriorityCategoryPicker({
  categories,
  value,
  onChange,
  loading = false,
  error = "",
  onRetry,
}) {
  const [isOpen, setIsOpen] = useState(false);
  const containerRef = useRef(null);
  const selectedCategory = categories.find(
    (category) => String(category.id) === String(value),
  );
  const groupedCategories = [1, 2, 3, 4]
    .map((tier) => ({
      tier,
      categories: categories.filter((category) => Number(category.tier) === tier),
    }))
    .filter((group) => group.categories.length > 0);

  useEffect(() => {
    const handlePointerDown = (event) => {
      if (!containerRef.current?.contains(event.target)) {
        setIsOpen(false);
      }
    };
    const handleKeyDown = (event) => {
      if (event.key === "Escape") {
        setIsOpen(false);
      }
    };

    document.addEventListener("pointerdown", handlePointerDown);
    document.addEventListener("keydown", handleKeyDown);
    return () => {
      document.removeEventListener("pointerdown", handlePointerDown);
      document.removeEventListener("keydown", handleKeyDown);
    };
  }, []);

  return (
    <div className="relative" ref={containerRef}>
      <button
        type="button"
        aria-haspopup="listbox"
        aria-expanded={isOpen}
        onClick={() => setIsOpen((open) => !open)}
        className="flex w-full items-center justify-between rounded-md border border-line bg-white px-3 py-2 text-left text-[12.5px] outline-none focus:border-brand"
      >
        <span className={selectedCategory ? "text-ink" : "text-steel"}>
          {selectedCategory?.name || "Choose a purpose category"}
        </span>
        <span aria-hidden="true" className="ml-3 text-steel">
          {isOpen ? "−" : "+"}
        </span>
      </button>
      {isOpen && (
        <div
          role="listbox"
          aria-label="Purpose categories grouped by tier"
          className="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border border-line bg-white p-2 shadow-xl"
        >
          {groupedCategories.map(({ tier, categories: tierCategories }) => (
            <section key={tier} aria-label={`Tier ${tier}`}>
              <h3 className="px-2 pb-1 pt-2 text-[10px] font-semibold uppercase tracking-wide text-steel">
                Tier {tier}
              </h3>
              {tierCategories.map((category) => (
                <button
                  key={category.id}
                  type="button"
                  role="option"
                  aria-selected={String(category.id) === String(value)}
                  onClick={() => {
                    onChange(category);
                    setIsOpen(false);
                  }}
                  className="block w-full rounded-md px-2 py-2 text-left hover:bg-blue-50 focus:bg-blue-50 focus:outline-none"
                >
                  <span className="block text-[12px] font-medium text-ink">
                    {category.name}
                  </span>
                  <span className="mt-0.5 block text-[10.5px] leading-relaxed text-steel">
                    {category.description}
                  </span>
                </button>
              ))}
            </section>
          ))}
          {loading && categories.length === 0 ? (
            <p className="px-2 py-3 text-[11px] text-steel" role="status">
              Loading purpose categories…
            </p>
          ) : error ? (
            <div className="px-2 py-3 text-[11px] text-rose-700" role="alert">
              <p>{error}</p>
              <button
                type="button"
                onClick={onRetry}
                className="mt-2 font-semibold underline"
              >
                Try again
              </button>
            </div>
          ) : categories.length === 0 ? (
            <div className="px-2 py-3 text-[11px] text-steel">
              <p>No purpose categories are configured for this resource type.</p>
              <button
                type="button"
                onClick={onRetry}
                className="mt-2 font-semibold underline"
              >
                Refresh categories
              </button>
            </div>
          ) : null}
        </div>
      )}
    </div>
  );
}

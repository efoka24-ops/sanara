import { useEffect } from 'react';

const SUFFIX = ' · Sanara';

/** T153 : titre complet affiché dans l'onglet, le pied de "Sanara" en moins pour la page d'accueil. */
export function pageTitle(title: string): string {
  return title ? `${title}${SUFFIX}` : 'Sanara';
}

/**
 * T153 : titre et description de la page (SEO), sans dépendance externe. `noIndex` retire une page
 * privée (code de suivi patient) des moteurs de recherche, pour ne pas laisser un code secret s'indexer.
 */
export function useDocumentMeta(title: string, description?: string, noIndex = false): void {
  useEffect(() => {
    const previousTitle = document.title;
    document.title = pageTitle(title);

    const description_ = document.querySelector('meta[name="description"]');
    const previousDescription = description_?.getAttribute('content') ?? null;
    if (description && description_) {
      description_.setAttribute('content', description);
    }

    let robots: Element | null = document.querySelector('meta[name="robots"]');
    const addedRobots = noIndex && robots === null;
    if (noIndex) {
      if (robots === null) {
        robots = document.createElement('meta');
        robots.setAttribute('name', 'robots');
        document.head.appendChild(robots);
      }
      robots.setAttribute('content', 'noindex, nofollow');
    }

    return () => {
      document.title = previousTitle;
      if (description && description_ && previousDescription !== null) {
        description_.setAttribute('content', previousDescription);
      }
      if (noIndex && robots) {
        if (addedRobots) robots.remove();
        else robots.setAttribute('content', 'index, follow');
      }
    };
  }, [title, description, noIndex]);
}

export type { Anomaly, AssistantProvider, OcrEngine, ReadLine, Reading } from './provider';
export { validateReading } from './provider';
export { parsePrescription, plain } from './parse';
export { matchCatalogue, similarity, type CatalogueItem, type Match } from './matching';
export { createLocalProvider } from './local';
export { learnedMatches, readKey, readText, type LearnedLink } from './learned';
export {
  autoQuoteAllowed,
  decideAutonomy,
  DEFAULT_RULES,
  suggestDowngrade,
  type AutonomyLevel,
  type AutonomyRules,
  type Candidate,
  type Decision,
  type HumanReason,
  type RegulatoryStatus,
} from './autonomy';
export {
  AUTO_QUOTABLE_STATUSES,
  canAutoQuote,
  guardMatches,
  type GuardedMatch,
} from './guardrails';

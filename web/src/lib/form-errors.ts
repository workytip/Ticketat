import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'
import { ApiError } from './api'

/**
 * Put the API's 422 validation errors on the matching form fields (the API uses the
 * same camelCase names as the forms). Returns the message to show above the form for
 * anything that is not a field error (401, 409, network...).
 */
export function applyApiErrors<T extends FieldValues>(error: unknown, setError: UseFormSetError<T>, fields: readonly Path<T>[]): string | null {
  if (!(error instanceof ApiError)) return 'errors.generic'
  if (error.isNetworkError) return 'errors.network'

  let unmatched = false
  for (const [field, messages] of Object.entries(error.errors)) {
    if ((fields as readonly string[]).includes(field)) {
      setError(field as Path<T>, { type: 'server', message: messages[0] })
    } else {
      unmatched = true
    }
  }

  return error.status === 422 && !unmatched ? null : error.message
}

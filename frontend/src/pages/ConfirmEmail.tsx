import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { authApi, getErrorMessage } from '@/services/api'
import { useAuth } from '@/hooks/useAuth'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'

export default function ConfirmEmail() {
  const [searchParams] = useSearchParams()
  const token = searchParams.get('token')
  const navigate = useNavigate()
  const { isAuthenticated, loading, refreshUser } = useAuth()
  const [confirming, setConfirming] = useState(false)

  const handleConfirm = async () => {
    if (!token) return
    setConfirming(true)
    try {
      await authApi.confirmEmail(token)
      await refreshUser()
      toast.success('Email changed. Other sessions have been signed out.')
      navigate('/')
    } catch (error) {
      toast.error(getErrorMessage(error, 'Failed to confirm the email'))
      setConfirming(false)
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center px-4">
      <Card className="w-full max-w-md">
        <CardHeader className="text-center">
          <CardTitle>Confirm your new email</CardTitle>
          <CardDescription>
            {!token
              ? 'This link is missing its token.'
              : isAuthenticated || loading
                ? 'You will use it to sign in from now on. Every other session will be signed out.'
                : 'Log in first, then open this link again.'}
          </CardDescription>
        </CardHeader>
        <CardContent>
          {isAuthenticated ? (
            <Button className="w-full" onClick={handleConfirm} disabled={!token || loading || confirming}>
              {confirming ? 'Confirming...' : 'Confirm email'}
            </Button>
          ) : (
            <Button asChild className="w-full">
              <Link to="/login">Go to login</Link>
            </Button>
          )}
        </CardContent>
      </Card>
    </div>
  )
}

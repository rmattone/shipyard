import { useState } from 'react'
import { toast } from 'sonner'
import { ExclamationTriangleIcon } from '@heroicons/react/24/outline'
import { Button } from '@/components/ui/button'
import { nginxApi } from '@/services/api'

interface NginxPublishNoticeProps {
  appId: number
  onPublished: () => void
}

export function NginxPublishNotice({ appId, onPublished }: NginxPublishNoticeProps) {
  const [publishing, setPublishing] = useState(false)

  const handlePublish = async () => {
    setPublishing(true)
    try {
      await nginxApi.publish(appId)
      toast.success('Nginx configuration published')
      onPublished()
    } catch (error: unknown) {
      const err = error as { response?: { data?: { message?: string } } }
      toast.error(err.response?.data?.message || 'Failed to publish the Nginx configuration')
    } finally {
      setPublishing(false)
    }
  }

  return (
    <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-yellow-200 bg-yellow-50 p-4 dark:border-yellow-900 dark:bg-yellow-950/20">
      <div className="flex items-start gap-2 text-sm text-yellow-800 dark:text-yellow-200">
        <ExclamationTriangleIcon className="mt-0.5 h-5 w-5 shrink-0" />
        <p>The Nginx configuration was not published. The server may still use the previous one, or not serve this site yet.</p>
      </div>
      <Button variant="outline" size="sm" onClick={handlePublish} disabled={publishing}>
        {publishing ? 'Publishing…' : 'Publish again'}
      </Button>
    </div>
  )
}

const DAYS_UNTIL_DEADLINE_NEEDS_ATTENTION = 7;
export function milestoneStatus(milestone, today = new Date()) {
    const todayText = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    const done = milestone.completed_tasks;
    const remaining = milestone.remaining_tasks;
    if (milestone.total_tasks > 0 && remaining === 0 && done === milestone.total_tasks) {
        return { key: 'complete', label: 'Complete' };
    }
    if (milestone.due_date !== null && milestone.due_date < todayText) {
        return { key: 'missed-deadline', label: 'Missed deadline' };
    }
    if (milestone.due_date !== null) {
        const daysUntil = calendarDaysBetween(todayText, milestone.due_date);
        if (daysUntil <= DAYS_UNTIL_DEADLINE_NEEDS_ATTENTION) {
            const committedRemaining = milestone.committed_remaining_tasks;
            const tooMuchCommittedWork = committedRemaining > Math.max(2, milestone.committed_assigned_team_members * 2);
            if (committedRemaining > 0 && (milestone.committed_tasks_without_team_assignee > 0 || tooMuchCommittedWork)) {
                return { key: 'needs-attention', label: 'Needs attention' };
            }
            return { key: 'due-soon', label: 'Due soon' };
        }
        return done > 0 ? { key: 'in-progress', label: 'In progress' } : { key: 'upcoming', label: 'Upcoming' };
    }
    if (done > 0)
        return { key: 'in-progress', label: 'In progress' };
    return { key: 'no-deadline', label: 'No deadline' };
}
function calendarDaysBetween(from, to) {
    const fromTime = Date.parse(`${from}T00:00:00Z`);
    const toTime = Date.parse(`${to}T00:00:00Z`);
    return Math.round((toTime - fromTime) / 86_400_000);
}

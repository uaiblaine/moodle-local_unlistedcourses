# Hand enrol_apply an instance without its role: a method that decides then refuses who applied through another.
s/"SELECT e\.\*, \{\$ctxfields\}/"SELECT e.id, e.courseid, e.enrol, e.status, e.enrolstartdate, e.enrolenddate, e.password, e.cost, e.customint1,
                            e.customint3, e.customint4, e.customint5, e.customint6, e.customint8, e.customtext2, {\$ctxfields}/;
